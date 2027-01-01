<?php
// What providers other than Keycloak answer, and what none should.
declare(strict_types=1);

group('Other providers');

$folder = sys_get_temp_dir() . '/provider-' . getmypid();
mkdir($folder);
exec("openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost -addext subjectAltName=IP:127.0.0.1,DNS:accounts.google.com"
    . " -keyout $folder/key.pem -out $folder/cert.pem 2>&1", $said, $failed);
assert_eq(0, $failed, implode("\n", $said));
$provider = proc_open([PHP_BINARY, __DIR__ . '/provider.php', $folder], [1 => ['file', "$folder/out", 'w'], 2 => ['file', "$folder/out", 'a']], $pipes);
for ($i = 0; $i < 100 && ($up = @fsockopen('127.0.0.1', 9443)) === false; $i++) {
    usleep(50_000);
}
is_resource($up) && fclose($up);

$other = [
    'STASHBIN_SSO_ISSUER' => 'https://127.0.0.1:9443', 'STASHBIN_SSO_CLIENT_ID' => 'us', 'STASHBIN_SSO_CLIENT_SECRET' => 'secret',
    'STASHBIN_SSO_CA' => "$folder/cert.pem", 'STASHBIN_SSO_LABEL' => 'Other', 'STASHBIN_SSO_GROUP' => null, 'STASHBIN_SSO_ADMIN_GROUP' => 'admins',
];
$answer = static function (string $name, int $status, mixed $body, int $delay = 0) use ($folder): void {
    file_put_contents("$folder/answer-" . preg_replace('/\W/', '_', $name), json_encode([$status, is_string($body) ? $body : json_encode($body), $delay]));
};
$discovery = [
    'issuer' => 'https://127.0.0.1:9443', 'authorization_endpoint' => 'https://127.0.0.1:9443/a',
    'token_endpoint' => 'https://127.0.0.1:9443/t', 'scopes_supported' => ['openid', 'offline_access'],
];
$answer('discovery', 200, $discovery);
$jwt = static fn (array $claims): string => 'e30.' . to_base64url(json_encode($claims + [
    'iss' => 'https://127.0.0.1:9443', 'aud' => 'us', 'exp' => time() + 300, 'iat' => time(),
])) . '.x';
// Signs somebody in with these claims; their renewal token is "renew-<sub>".
$enter = static function (string $at, array $claims, array $tokens = []) use ($answer, $jwt): Http {
    $browser = new Http($at);
    parse_str((string) parse_url((string) $browser->get('/sso.php')->header('Location'), PHP_URL_QUERY), $asked);
    $code = random_token(8);
    $answer($code, 200, $tokens + ['id_token' => $jwt($claims + ['nonce' => $asked['nonce']]), 'refresh_token' => 'renew-' . $claims['sub']]);
    $browser->get('/sso.php?' . http_build_query(['code' => $code, 'state' => $asked['state']]));
    return $browser;
};

try {
    with_instance($other, static function (string $at) use ($answer, $discovery, $jwt, $enter, $is_in, $row, $age, $create, $message, $other, $user): void {
        test('Google, which gives neither a user name nor groups, signs people in', function () use ($at, $enter, $is_in, $row) {
            assert_true($is_in($enter($at, ['sub' => 'g1', 'email' => 'gina@example.com', 'hd' => 'example.com'])), 'in');
            assert_eq('sso', $row('gina@example.com')['source'], 'under their address');
        });

        test('somebody the provider wants to see again is out alone; the others are still checked', function () use ($at, $answer, $enter, $is_in, $age) {
            $people = [];
            foreach (['hugo', 'ines'] as $name) {
                $people[$name] = $enter($at, ['sub' => $name, 'preferred_username' => $name]);
                assert_true($is_in($people[$name]), $name);
                $age($name, 1000);
            }
            $answer('renew-hugo', 400, ['error' => 'interaction_required']);
            assert_eq(false, $is_in($people['hugo']), 'a second factor is due');
            assert_eq(false, $is_in($people['ines']), 'and the one who left right after is noticed');
        });

        test('calls sent together after a long rest all wait for the answer', function () use ($at, $answer, $jwt, $enter, $row, $age, $other) {
            $enter($at, ['sub' => 'jade', 'preferred_username' => 'jade']);
            $token = create_token((int) $row('jade')['id'], 'weekly', null);
            $before = getenv();
            foreach ($other as $key => $value) {
                putenv($value === null ? $key : "$key=$value");
            }
            foreach ([200 => 'in', 400 => 'out'] as $status => $expected) {
                $answer('renew-jade', $status, $status === 200
                    ? ['id_token' => $jwt(['sub' => 'jade', 'preferred_username' => 'jade']), 'refresh_token' => 'renew-jade']
                    : ['error' => 'invalid_grant'], 1);
                $age('jade', 90000);
                $said = at_once('ini_set("error_log", "/dev/null"); echo token_owner($argv[3]) === null ? "out" : "in";', array_fill(0, 8, [$token]));
                assert_eq([$expected], array_values(array_unique($said)), "answered $status: " . implode(' ', $said));
            }
            foreach ($other as $key => $value) {
                putenv("$key=$before[$key]");
            }
        });

        test('links issued by an administrator who left open nothing, whether or not they came back', function () use ($at, $answer, $enter, $is_in, $row, $age, $user) {
            foreach ([true, false] as $comes_back) {
                $browser = $enter($at, ['sub' => 'kim', 'preferred_username' => 'kim', 'groups' => ['admins']]);
                $link = invite_account((int) $row('kim')['id'], (int) $row($user)['id']);
                $open = static fn (): string => (new Http($at))->submit('/invite.php', ['token' => $link, 'new' => 'taken over', 'again' => 'taken over'])->body;
                $age('kim', 1000);
                if ($comes_back) {
                    assert_eq(false, $is_in($browser), 'signed out');
                    assert_eq(null, $row($user)['invite_hash'], 'the link is withdrawn');
                }
                assert_not_contains('login.php"', substr($open(), (int) strpos($open(), '<main')), 'the link opens nothing');
                assert_true(verify_credentials('tester', 'taken over') === null, 'and the password stays');
            }
        });

        test('nonsense is refused without a crash', function () use ($at, $answer, $discovery, $enter, $is_in, $message) {
            $say = 'Other ne répond pas, ou refuse';
            $replayed = $enter($at, ['sub' => 'x', 'preferred_username' => 'x', 'nonce' => 'of another attempt']);
            assert_eq(false, $is_in($replayed), 'a token made for another attempt');
            assert_contains($say, $message($replayed), 'and it is said');
            foreach ([['id_token' => ['x']], ['id_token' => ''], ['id_token' => 'a.b.c']] as $tokens) {
                $browser = $enter($at, ['sub' => 'x', 'preferred_username' => 'x'], $tokens);
                assert_eq(false, $is_in($browser), json_encode($tokens));
                assert_contains($say, $message($browser), json_encode($tokens));
            }
            $late = $enter($at, ['sub' => 'x', 'preferred_username' => 'x', 'iat' => time() + 4000, 'exp' => time() + 5000]);
            assert_contains($say, $message($late), 'a clock that is wrong is not blamed on the person');
            foreach ([['issuer' => ['x']] + $discovery, ['token_endpoint' => 'http://127.0.0.1/'] + $discovery, [], '<html>', '"text"'] as $page) {
                $answer('discovery', 200, $page);
                $browser = new Http($at);
                $response = $browser->get('/sso.php');
                assert_eq([302, 'login.php'], [$response->status, $response->header('Location')], json_encode($page));
                assert_contains($say, $message($browser), json_encode($page));
            }
            $answer('discovery', 200, $discovery);
        });
    });
    test('a renewal that was not asked for is left alone', function () use ($enter, $row, $age, $other, $answer) {
        $root = "    'sso' => null,";
        foreach ($other as $key => $value) {
            $before[$key] = getenv($key);
            putenv($value === null ? $key : "$key=$value");
        }
        try {
            with_config($root, "    'sso' => ['offline' => false],", static function (string $at) use ($enter, $row, $age, $answer): void {
                $browser = $enter($at, ['sub' => 'lena', 'preferred_username' => 'lena']);
                assert_eq(0, (int) db()->query('SELECT COUNT(*) FROM sso_grants WHERE user_id = ' . (int) $row('lena')['id'])->fetchColumn(), 'not kept');
                $answer('renew-lena', 400, ['error' => 'invalid_grant']);
                $age('lena', 20 * 3600);
                assert_eq(200, $browser->get('/secrets.php')->status, 'she stays for the day that is promised');
                $age('lena', 25 * 3600);
                assert_eq(302, $browser->get('/secrets.php')->status, 'and no longer');
            });
        } finally {
            foreach ($before as $key => $value) {
                putenv($value === false ? $key : "$key=$value");
            }
        }
    });

    $google = 'https://accounts.google.com:9443';
    $answer('discovery', 200, [
        'issuer' => $google, 'authorization_endpoint' => "$google/a", 'token_endpoint' => "$google/t", 'scopes_supported' => ['openid', 'email', 'profile'],
    ]);
    $theirs = ['STASHBIN_SSO_ISSUER' => $google, 'STASHBIN_SSO_GROUPS_CLAIM' => 'hd', 'STASHBIN_SSO_GROUP' => 'example.com', 'STASHBIN_SSO_ADMIN_GROUP' => null] + $other;
    with_instance($theirs, static function (string $at) use ($answer, $jwt, $google, $is_in, $row, $age, $create): void {
        test('with Google too, somebody who leaves is out at the next check', function () use ($at, $answer, $jwt, $google, $is_in, $row, $age, $create) {
            $claims = ['iss' => $google, 'sub' => 'nora', 'email' => 'nora@example.com', 'hd' => 'example.com'];
            // Comes back from Google with these tokens; says what we asked for.
            $visit = static function (Http $browser, string $address, array $tokens) use ($answer, $jwt, $claims): array {
                parse_str((string) parse_url($address, PHP_URL_QUERY), $asked);
                $code = random_token(8);
                $answer($code, 200, $tokens + ['id_token' => $jwt($claims + ['nonce' => $asked['nonce']])]);
                return [$asked, (string) $browser->get('/sso.php?' . http_build_query(['code' => $code, 'state' => $asked['state']]))->header('Location')];
            };
            $browser = new Http($at);
            // She had already agreed, so Google does not give what only comes with that.
            [$asked, $next] = $visit($browser, (string) $browser->get('/sso.php')->header('Location'), []);
            assert_eq(['offline', null], [$asked['access_type'], $asked['prompt'] ?? null], 'asked without a question');
            [$asked, $next] = $visit($browser, $next, ['refresh_token' => 'renew-nora']);
            assert_eq(['consent', 'index.php'], [$asked['prompt'], $next], 'then with one, and she is in');

            [, $next] = $visit($again = new Http($at), (string) $again->get('/sso.php')->header('Location'), []);
            assert_eq('index.php', $next, 'the next time, what we hold is enough');
            $token = create_token((int) $row('nora@example.com')['id'], 'nightly', null);
            $answer('renew-nora', 200, ['id_token' => $jwt(array_diff_key($claims, ['hd' => 1]))]);
            $age('nora@example.com', 1000);
            assert_eq([true, 400], [$is_in($browser), $create($token, $at)], 'still there, although Google repeats less');
            $answer('renew-nora', 400, ['error' => 'invalid_grant']);
            $age('nora@example.com', 1000);
            assert_eq([false, 401], [$is_in($browser), $create($token, $at)], 'out a quarter of an hour after she left');
        });
    });
} finally {
    proc_terminate($provider);
    array_map('unlink', glob("$folder/*"));
    rmdir($folder);
}
