<?php
// Signing in through the company's OpenID Connect provider, played against
// Keycloak: see tests/run.sh.
declare(strict_types=1);

require __DIR__ . '/lib.php';
require dirname(__DIR__) . '/src/bootstrap.php';

$base = getenv('STASHBIN_URL') ?: 'http://127.0.0.1';
$user = getenv('STASHBIN_USER') ?: 'tester';
$pass = getenv('STASHBIN_PASS') ?: 'testpassword';
$settings = sso_settings(config());

// One request to Keycloak. $jar keeps the cookies of one visitor there.
$call = static function (string $method, string $url, mixed $body = null, array $headers = [], ?string $jar = null): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_CAINFO => '/tls/ca.pem', CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20,
    ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]) + ($jar === null ? [] : [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]));
    $answer = (string) curl_exec($curl);
    $size = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    preg_match('/^location: *(\S+)/mi', substr($answer, 0, $size), $m);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    unset($curl);
    return ['status' => $status, 'location' => $m[1] ?? '', 'body' => substr($answer, $size)];
};

// The company's administrator, who does here what happens in a company.
$boss = static function (string $method, string $path, ?array $body = null) use ($call): array {
    static $token = null;
    static $until = 0;
    if (time() > $until) {
        $answer = $call('POST', 'https://sso:8443/realms/master/protocol/openid-connect/token', http_build_query([
            'grant_type' => 'password', 'client_id' => 'admin-cli', 'username' => 'admin', 'password' => 'admin',
        ]));
        $token = json_decode($answer['body'], true)['access_token'] ?? throw new RuntimeException($answer['body']);
        $until = time() + 30;
    }
    $answer = $call($method, "https://sso:8443/admin/realms/example$path", $body === null ? null : json_encode($body), [
        "Authorization: Bearer $token", 'Content-Type: application/json',
    ]);
    assert_true($answer['status'] < 300, "$method $path: {$answer['status']} {$answer['body']}");
    return json_decode($answer['body'], true) ?? [];
};
$who = static fn (string $name): array => $boss('GET', "/users?exact=true&username=$name")[0];
$change = static function (string $name, array $with) use ($boss, $who): void {
    $person = $who($name);
    $boss('PUT', "/users/{$person['id']}", $with + $person);
};
$group = static function (string $verb, string $name, string $group) use ($boss, $who): void {
    $id = array_column($boss('GET', '/groups'), 'id', 'name')[$group];
    $boss($verb === 'join' ? 'PUT' : 'DELETE', "/users/{$who($name)['id']}/groups/$id");
};

// The provider's half of the round trip: from the address we send the browser to,
// to the one it is sent back to.
$at_provider = static function (string $address, string $name, string $password) use ($call): string {
    $jar = (string) tempnam(sys_get_temp_dir(), 'sso');
    $page = $call('GET', $address, jar: $jar);
    preg_match('/action="([^"]+)"/', $page['body'], $m);
    assert_true(isset($m[1]), "the provider shows a form: {$page['status']} " . substr(strip_tags($page['body']), 0, 300));
    $answer = $call('POST', html_entity_decode($m[1]), http_build_query(['username' => $name, 'password' => $password]), jar: $jar);
    unlink($jar);
    return $answer['location'];
};
$path = static fn (string $address): string => '/sso.php?' . parse_url($address, PHP_URL_QUERY);
$sign_in = static function (string $name, ?string $at = null) use ($base, $at_provider, $path): array {
    $browser = new Http($at ?? $base);
    $back = $at_provider((string) $browser->get('/sso.php')->header('Location'), $name, ucfirst($name) . '-pass-1');
    return [$browser->get($path($back)), $browser];
};
$is_in = static fn (Http $browser): bool => $browser->get('/secrets.php')->status === 200;
$row = static function (string $name): array|false {
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$name]);
    return $stmt->fetch();
};
// As if the provider had last been asked this long ago.
$age = static function (string $name, int $seconds) use ($row): void {
    db()->prepare('UPDATE users SET verified = ? WHERE username = ?')->execute([time() - $seconds, $name]);
    db()->prepare('UPDATE sso_grants SET asked = 0 WHERE user_id = ?')->execute([$row($name)['id']]);
    db()->exec("DELETE FROM milestones WHERE name = 'sso_down'");
};
$create = static fn (string $token, ?string $at = null): int => (new Http($at ?? $base))->request('POST', '/api.php', '{}', [
    'Authorization' => "Bearer $token", 'Content-Type' => 'application/json',
])->status;
$message = static fn (Http $browser): string => $browser->get('/login.php')->body;

group('Single sign-on');

test('the sign-in page leads to the provider, which is told no secret', function () use ($base, $settings) {
    $browser = new Http($base);
    // A form would be stopped by our own policy: form-action follows redirects.
    assert_matches('/<a [^>]*id="sso" href="sso\.php[^>]*>Se connecter avec Keycloak</', $browser->get('/login.php')->body, 'a link');
    $address = (string) $browser->get('/sso.php')->header('Location');
    parse_str((string) parse_url($address, PHP_URL_QUERY), $asked);
    assert_true(str_starts_with($address, 'https://sso:8443/realms/example/'), $address);
    assert_eq(['code', 'S256', "$base/sso.php"], [$asked['response_type'], $asked['code_challenge_method'], $asked['redirect_uri']], 'what is asked');
    assert_contains('offline_access', $asked['scope'], 'and the right to ask again later');
    assert_not_contains($settings['client_secret'], urldecode($address), 'without the client secret');
});

test('signing in there opens an account here, and no password goes by', function () use ($sign_in, $is_in, $row, $user, $pass) {
    [$answer, $alice] = $sign_in('alice');
    assert_eq([302, 'index.php'], [$answer->status, $answer->header('Location')], 'the address with the code is left at once');
    assert_true($is_in($alice), 'signed in');
    $account = $row('alice');
    assert_eq(['sso', 0, 'directory:'], [$account['source'], (int) $account['is_admin'], $account['pass_hash']], 'an ordinary account, without a password');
    $form = new Http(getenv('STASHBIN_URL') ?: 'http://127.0.0.1');
    assert_contains('Identifiants incorrects.', $form->attemptLogin('alice', 'Alice-pass-1')->body, 'its password is worth nothing in our form');
});

test('the group of administrators makes one', function () use ($sign_in) {
    assert_eq(200, $sign_in('bob')[1]->get('/admin.php')->status, 'the administration opens');
});

test('somebody outside the group is recognised, and refused', function () use ($sign_in, $is_in, $row, $message) {
    [$answer, $carol] = $sign_in('carol');
    assert_eq('login.php', $answer->header('Location'), 'back to the sign-in page');
    assert_contains('vous n’avez pas accès à StashBin', $message($carol), 'told why');
    assert_eq([false, false], [$is_in($carol), $row('carol')], 'without an account');
});

test('an answer only works once, in the browser that asked for it', function () use ($base, $at_provider, $path, $is_in, $message) {
    $browser = new Http($base);
    $back = $path($at_provider((string) $browser->get('/sso.php')->header('Location'), 'alice', 'Alice-pass-1'));
    // The address an attacker would have the victim open, to sign them in as somebody else.
    $victim = new Http($base);
    $victim->get('/sso.php');
    $victim->get($back);
    assert_eq(false, $is_in($victim), 'not in another browser');
    assert_contains('a commencé dans un autre navigateur', $message($victim), 'told why');
    $browser->get($back);
    assert_true($is_in($browser), 'in the right one');
    $browser->post('/logout.php', ['csrf' => $browser->csrfToken()]);
    $browser->get($back);
    assert_eq(false, $is_in($browser), 'not twice');
});

test('whoever clicked twice comes back from either tab', function () use ($base, $at_provider, $path, $is_in, $message) {
    $browser = new Http($base);
    $tabs = array_map(static fn (): string => (string) $browser->get('/sso.php')->header('Location'), range(1, 2));
    $first = $browser->get($path($at_provider($tabs[0], 'alice', 'Alice-pass-1')));
    assert_eq('index.php', $first->header('Location'), 'the first one works although there was a second');
    assert_true($is_in($browser), 'signed in');
    $second = $browser->get($path($at_provider($tabs[1], 'alice', 'Alice-pass-1')));
    assert_eq(['index.php', true], [$second->header('Location'), $is_in($browser)], 'the second one finds the door open');
});

test('whoever was turned away can choose another account', function () use ($sign_in, $base) {
    $asked = static function (Http $browser): ?string {
        parse_str((string) parse_url((string) $browser->get('/sso.php')->header('Location'), PHP_URL_QUERY), $asked);
        return $asked['prompt'] ?? null;
    };
    [, $carol] = $sign_in('carol');
    assert_eq(['login', null], [$asked($carol), $asked($carol)], 'the provider is told to ask who they are, once');
    assert_eq(null, $asked(new Http($base)), 'and not for somebody who was not');
});

test('somebody can stay signed in, if they ask to', function () use ($base, $at_provider, $path, $is_in, $row, $age, $change) {
    $enter = static function (string $link) use ($base, $at_provider, $path): Http {
        $browser = new Http($base);
        assert_matches('/id="sso(-remember)?" href="' . preg_quote($link) . '"/', html_entity_decode($browser->get('/login.php')->body), 'offered');
        $browser->get($path($at_provider((string) $browser->get("/$link")->header('Location'), 'alice', 'Alice-pass-1')));
        return $browser;
    };
    $kept = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM remembered_logins WHERE user_id = ' . (int) $row('alice')['id'])->fetchColumn();
    $before = $kept();
    $enter('sso.php');
    assert_eq($before, $kept(), 'not by default');
    $browser = $enter('sso.php?remember=1');
    assert_eq($before + 1, $kept(), 'asked for');
    $later = $browser->withoutSession();
    assert_true($is_in($later), 'without its session');
    $change('alice', ['enabled' => false]);
    $age('alice', 1000);
    assert_eq([false, false], [$is_in($later), $is_in($browser->withoutSession())], 'but not once the company says no');
    $change('alice', ['enabled' => true]);
});

test('a code taken from somebody else is worth nothing with our own attempt', function () use ($base, $at_provider, $path, $is_in) {
    $theirs = new Http($base);
    parse_str((string) parse_url($at_provider((string) $theirs->get('/sso.php')->header('Location'), 'bob', 'Bob-pass-1'), PHP_URL_QUERY), $stolen);
    $thief = new Http($base);
    parse_str((string) parse_url((string) $thief->get('/sso.php')->header('Location'), PHP_URL_QUERY), $own);
    $thief->get('/sso.php?' . http_build_query(['code' => $stolen['code'], 'state' => $own['state']]));
    assert_eq(false, $is_in($thief), 'refused');
});

test('whatever comes back in the address is refused politely', function () use ($base, $is_in, $message) {
    foreach (['?state=x', '?state[]=x&code=y', '?error=access_denied', '?state=&code=', "?state=%00&code=%ff"] as $query) {
        $browser = new Http($base);
        assert_eq('login.php', $browser->get("/sso.php$query")->header('Location'), $query);
        assert_eq(false, $is_in($browser), $query);
    }
    foreach ([
        [['error' => 'access_denied'], 'Connexion annulée'],
        [['error' => 'server_error'], 'Keycloak ne répond pas, ou refuse'],
        [['error' => 'temporarily_unavailable', 'error_description' => "x\xff"], 'Keycloak ne répond pas, ou refuse'],
        [['code' => 'made-up'], 'Réessayez'],
        [['code' => 'x', 'iss' => 'https://elsewhere'], 'Réessayez'],
    ] as [$answer, $words]) {
        $browser = new Http($base);
        parse_str((string) parse_url((string) $browser->get('/sso.php')->header('Location'), PHP_URL_QUERY), $own);
        $browser->get('/sso.php?' . http_build_query($answer + ['state' => $own['state']]));
        assert_contains($words, $message($browser), json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE));
    }
});

test('what keeps people out is in the log', function () use ($sign_in, $at_provider) {
    $log = (string) tempnam(sys_get_temp_dir(), 'log');
    foreach ([[], ['STASHBIN_SSO_GROUPS_CLAIM' => 'roles']] as $env) {
        with_instance($env, static function (string $at) use ($sign_in): void {
            $sign_in('carol', $at);
            $browser = new Http($at);
            parse_str((string) parse_url((string) $browser->get('/sso.php')->header('Location'), PHP_URL_QUERY), $own);
            $browser->get('/sso.php?' . http_build_query(['error' => 'invalid_scope', 'error_description' => "no such\nscope", 'state' => $own['state']]));
        }, $log);
        $said[] = (string) file_get_contents($log);
    }
    assert_matches('/turns "carol" away: not in "group"; the provider gives \d+ value\(s\) in "groups"/', $said[0], 'not in the group');
    assert_contains('the provider gives no "roles" at all', $said[1], 'a claim that was never added');
    assert_contains('["invalid_scope","no such\\nscope"]', $said[0], 'what the provider complains about, on one line');
});

test('an answer in the name of another provider, or that took too long, is refused with a good code', function () use ($base, $at_provider, $path, $is_in) {
    $answered = static function () use ($base, $at_provider, $path): array {
        $browser = new Http($base);
        return [$browser, $path($at_provider((string) $browser->get('/sso.php')->header('Location'), 'alice', 'Alice-pass-1'))];
    };
    [$browser, $back] = $answered();
    assert_contains('iss=', $back, 'the provider says who it is');
    $browser->get((string) preg_replace('/iss=[^&]*/', 'iss=' . urlencode('https://elsewhere'), $back));
    assert_eq(false, $is_in($browser), 'not from elsewhere');

    [$browser, $back] = $answered();
    $file = session_save_path() ?: sys_get_temp_dir();
    $attempts = array_filter(glob("$file/sess_*"), static fn (string $one): bool => str_contains((string) file_get_contents($one), '"verifier"'));
    assert_true($attempts !== [], 'the attempt is in a session');
    foreach ($attempts as $one) {
        file_put_contents($one, preg_replace_callback('/"at";i:(\d+)/', static fn (array $m): string => '"at";i:' . ((int) $m[1] - SSO_ATTEMPT - 5), (string) file_get_contents($one)));
    }
    $browser->get($back);
    assert_eq(false, $is_in($browser), 'nor a quarter of an hour later');

    [$browser, $back] = $answered();
    $browser->get($back);
    assert_true($is_in($browser), 'the same, left alone, signs in');
});

test('somebody disabled here stays out', function () use ($sign_in, $is_in, $row) {
    [, $alice] = $sign_in('alice');
    change_account((int) $row('alice')['id'], 'disable');
    assert_eq([false, false], [$is_in($alice), $is_in($sign_in('alice')[1])], 'before and after');
    change_account((int) $row('alice')['id'], 'enable');
});

test('its password is not ours to change, reset or invite for', function () use ($sign_in, $row, $user) {
    [, $alice] = $sign_in('alice');
    assert_contains('Vous vous connectez avec Keycloak', $alice->get('/account.php')->body, 'told where');
    [$admin, $target] = [(int) $row($user)['id'], (int) $row('alice')['id']];
    assert_eq([null, false], [invite_account($admin, $target), manage_account($admin, $target, 'promote')], 'neither link nor promotion');
});

test('a namesake gets an account of their own, and takes nothing', function () use ($base, $at_provider, $path, $sign_in, $is_in, $row, $change) {
    $local = create_account('dave', password_hash('a long password', PASSWORD_DEFAULT));
    // Keycloak lets a name be changed: here, to that of one of our accounts, then
    // to that of somebody else.
    $id = (int) $row('alice')['id'];
    foreach (['dave' => $local, 'bob' => (int) $row('bob')['id']] as $name => $holder) {
        if ($name === 'bob') {
            $change('bob', ['username' => 'robert']);
        }
        $change($name === 'dave' ? 'alice' : 'dave', ['username' => $name]);
        $browser = new Http($base);
        $browser->get($path($at_provider((string) $browser->get('/sso.php')->header('Location'), $name, 'Alice-pass-1')));
        assert_true($is_in($browser), "signs in as $name");
        assert_eq($holder, (int) $row($name)['id'], "$name keeps the name");
        assert_matches('/^' . $name . '~[0-9a-f]{6}$/', (string) account_name($id), 'the newcomer gets a mark');
    }
    $change('bob', ['username' => 'alice']);
    $change('robert', ['username' => 'bob']);
    delete_account($local);
    $sign_in('alice');
    assert_eq($id, (int) $row('alice')['id'], 'one account all along');
});

test('an account from before is handed over with its secrets, and what was created since', function () use ($sign_in, $is_in, $row, $age) {
    $local = create_account('dana', password_hash('a long password', PASSWORD_DEFAULT));
    [, $alice] = $sign_in('alice');
    $newcomer = (int) $row('alice')['id'];
    $paste = static fn (string $id, int $owner) => db()->prepare('INSERT INTO pastes (id, payload, created, delete_hash, owner_id) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, '{}', time(), 'x', $owner]);
    $paste('merge-before-1234', $local);
    $paste('merge-since-12345', $newcomer);
    $token = create_token($newcomer, 'since', null);
    assert_eq(1, run_cli('user.php', ['link', 'dana'])[0], 'not without saying to whom');
    assert_eq(1, run_cli('user.php', ['link', 'alice', 'dana'])[0], 'nor the other way round');
    [$code, $said] = run_cli('user.php', ['link', 'dana', 'alice']);
    assert_eq(0, $code, $said);
    assert_eq(false, $row('alice'), 'the newer account is gone');
    assert_eq([false, null], [$is_in($alice), verify_credentials('dana', 'a long password')], 'what was open closes, and the old password is dead');
    [, $alice] = $sign_in('alice');
    assert_eq($local, (int) $row('alice')['id'], 'she signs in to the old one, under the name the company gives');
    $list = $alice->get('/secrets.php')->body;
    assert_contains('merge-before-1234', $list, 'her secrets from before');
    assert_contains('merge-since-12345', $list, 'and those since');
    $age('alice', 1000);
    assert_true(token_owner($token) !== null, 'her token goes on, and the provider can still be asked');
    db()->exec("DELETE FROM pastes WHERE id LIKE 'merge-%'");
});

group('Leaving the company');

test('somebody disabled there is out at the next check; their tokens wait', function () use ($sign_in, $is_in, $row, $age, $change, $create) {
    [, $alice] = $sign_in('alice');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    $age('alice', 1000);
    assert_eq([true, 400], [$is_in($alice), $create($token)], 'in, as long as the provider says so');
    $change('alice', ['enabled' => false]);
    assert_true($is_in($alice), 'still in while the last answer is recent');
    $age('alice', 1000);
    assert_eq(false, $is_in($alice), 'out');
    assert_eq(401, $create($token), 'the token stops');
    $change('alice', ['enabled' => true]);
    assert_eq(401, $create($token), 'and does not start again by itself');
    assert_eq(false, $is_in($alice), 'nor does the session');
    $sign_in('alice');
    assert_eq(400, $create($token), 'until she signs in');
});

test('a token stops by itself, without anybody signing in', function () use ($sign_in, $row, $age, $change, $create) {
    $sign_in('alice');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    $change('alice', ['enabled' => false]);
    $age('alice', 1000);
    assert_eq(401, $create($token), 'refused');
    $change('alice', ['enabled' => true]);
});

test('taken out of the group, or of every group, tokens wait for the next sign-in', function () use ($sign_in, $is_in, $row, $age, $group, $create) {
    foreach ([true, false] as $elsewhere) {
        [, $alice] = $sign_in('alice');
        $token = create_token((int) $row('alice')['id'], 'backup', null);
        if ($elsewhere) {
            $group('join', 'alice', 'others');
        }
        $group('leave', 'alice', 'stashbin');
        $age('alice', 1000);
        assert_eq([false, 401], [$is_in($alice), $create($token)], 'out');
        assert_eq('login.php', $sign_in('alice')[0]->header('Location'), 'and cannot come back');
        $group('join', 'alice', 'stashbin');
        if ($elsewhere) {
            $group('leave', 'alice', 'others');
        }
        $sign_in('alice');
        assert_eq(400, $create($token), 'they work again');
    }
});

test('leaving the administrators takes the administration back', function () use ($sign_in, $is_in, $age, $group) {
    [, $bob] = $sign_in('bob');
    $group('leave', 'bob', 'stashbin-admins');
    $age('bob', 1000);
    assert_true($is_in($bob), 'still signed in');
    assert_eq(302, $bob->get('/admin.php')->status, 'no longer an administrator');
    $group('join', 'bob', 'stashbin-admins');
});

test('twenty requests at the moment of the check ask once, and all go through', function () use ($sign_in, $row, $age, $boss) {
    // A provider that takes a renewal used twice for a stolen one.
    $boss('PUT', '', ['revokeRefreshToken' => true, 'refreshTokenMaxReuse' => 0]);
    [, $alice] = $sign_in('alice');
    $token = create_token((int) $row('alice')['id'], 'crowd', null);
    foreach ([1, 2, 3] as $round) {
        $age('alice', 1000);
        $said = at_once('echo token_owner($argv[3]) === null ? "out" : "in";', array_fill(0, 20, [$token]));
        assert_eq(['in'], array_values(array_unique($said)), "nobody is turned away, round $round");
        assert_true((int) $row('alice')['verified'] > time() - 60, "and the provider was asked, round $round");
    }
    $boss('PUT', '', ['revokeRefreshToken' => false]);
});

test('a clock set back does not put the next check off', function () use ($sign_in, $is_in, $row, $age, $change) {
    [, $alice] = $sign_in('alice');
    $change('alice', ['enabled' => false]);
    $age('alice', -100000);
    db()->prepare('UPDATE sso_grants SET asked = ? WHERE user_id = ?')->execute([time() + 100000, $row('alice')['id']]);
    assert_eq(false, $is_in($alice), 'an answer from the future is no answer');
    $change('alice', ['enabled' => true]);
});

group('When the provider does not answer');

test('our own accounts still sign in, and nobody is thrown out by a mistake', function () use ($sign_in, $is_in, $row, $age, $create, $user, $pass, $message) {
    $sign_in('alice');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    foreach ([
        'gone' => ['STASHBIN_SSO_ISSUER' => 'https://127.0.0.1:1/realms/example'],
        'another provider' => ['STASHBIN_SSO_ISSUER' => 'https://sso:8443/realms/master'],
        'wrong secret' => ['STASHBIN_SSO_CLIENT_SECRET' => 'wrong'],
        'wrong client' => ['STASHBIN_SSO_CLIENT_ID' => 'nobody'],
        'unknown authority' => ['STASHBIN_SSO_CA' => '/etc/ssl/certs/ca-certificates.crt'],
        'no authority' => ['STASHBIN_SSO_CA' => '/nowhere.pem'],
        'no name given' => ['STASHBIN_SSO_NAME' => 'missing'],
        'in the clear' => ['STASHBIN_SSO_ISSUER' => 'http://sso:8080/realms/example'],
    ] as $what => $env) {
        // The last answer holds whether the provider was refused or believed: only
        // this tells which, and it is what an administrator runs.
        [$code, $said] = run_cli('sso.php', [], '', $env);
        assert_eq($what === 'no name given' ? 0 : 1, $code, "$what: bin/sso.php, $said");
        assert_true($what !== 'unknown authority' || str_contains(strtolower($said), 'certificate'), "the certificate is what is wrong: $said");
        with_instance($env, static function (string $at) use ($create, $token, $age, $what, $user, $pass): void {
            $age('alice', 1000);
            assert_eq(400, $create($token, $at), "$what: the last answer holds");
            assert_eq(302, (new Http($at))->attemptLogin($user, $pass)->status, "$what: ours sign in");
        });
    }
    [$code, $said] = run_cli('sso.php');
    assert_eq([0, true], [$code, str_contains($said, 'It accepts the client secret.')], "as it is set up: $said");
    with_instance(['STASHBIN_SSO_ISSUER' => 'https://127.0.0.1:1/x'], static function (string $at) use ($create, $token, $age, $message): void {
        $age('alice', 90000);
        assert_eq(503, $create($token, $at), 'but not for more than a day, without calling the token revoked');
        $browser = new Http($at);
        assert_eq('login.php', $browser->get('/sso.php')->header('Location'), 'the button comes back');
        assert_contains('Keycloak ne répond pas', $message($browser), 'and says why');
    });
    $age('alice', 90000);
    assert_eq(400, $create($token), 'nothing was lost once it answers again');
});

test('Google without a group is off, and the status page says why', function () use ($user, $pass, $message) {
    with_instance(['STASHBIN_SSO_ISSUER' => 'https://accounts.google.com', 'STASHBIN_SSO_GROUP' => null], static function (string $at) use ($user, $pass, $message): void {
        $browser = new Http($at);
        assert_eq('login.php', $browser->get('/sso.php')->header('Location'), 'nobody is sent there');
        $admin = new Http($at);
        $admin->login($user, $pass);
        assert_contains('répond de n’importe qui', html_entity_decode($admin->get('/admin.php')->body), 'said');
    });
});

test('without the setting, its accounts open nothing', function () use ($sign_in, $row, $create) {
    $sign_in('alice');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    with_instance(['STASHBIN_SSO_ISSUER' => null], static function (string $at) use ($create, $token): void {
        assert_eq(401, $create($token, $at), 'the token');
        assert_eq('index.php', (new Http($at))->get('/sso.php')->header('Location'), 'and there is no way in');
        assert_not_contains('id="sso"', (new Http($at))->get('/login.php')->body, 'nor a button');
    });
});

test('the administration page reports on it, without its secret', function () use ($base, $user, $pass, $settings) {
    $admin = new Http($base);
    $admin->login($user, $pass);
    $page = $admin->get('/admin.php')->body;
    assert_contains('Le fournisseur de connexion unique répond.', $page, 'fine');
    assert_not_contains(e($settings['client_secret']), $page, 'no secret');
    with_instance(['STASHBIN_SSO_ISSUER' => 'https://sso:8443/realms/missing'], static function (string $at) use ($user, $pass): void {
        $admin = new Http($at);
        $admin->login($user, $pass);
        assert_contains('Le fournisseur de connexion unique ne répond pas', $admin->get('/admin.php')->body, 'not found');
    });
    with_instance(['STASHBIN_SSO_CLIENT_SECRET' => 'ran out'], static function (string $at) use ($user, $pass): void {
        $admin = new Http($at);
        $admin->login($user, $pass);
        assert_contains('répond, mais refuse StashBin', $admin->get('/admin.php')->body, 'a secret that ran out');
    });
});

require __DIR__ . '/sso/answers.php';

exit(summary('Single sign-on'));
