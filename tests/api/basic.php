<?php
// Creating a secret from a program: HTTP Basic, and clients/stash.php.
declare(strict_types=1);

group('Creation by a program — HTTP Basic');

// No cookie, no CSRF token: what curl -u sends.
$program = static function (string $user, string $pass, array $headers = [], ?array $body = null) use ($base): Response {
    $body ??= ['payload' => sealed_payload(), 'expire' => '1h'];
    return (new Http($base))->post('/api.php', json_encode($body), $headers + [
        'Authorization' => 'Basic ' . base64_encode("$user:$pass"),
        'Content-Type' => 'application/json',
    ]);
};
$forgive = static fn () => db()->exec('DELETE FROM login_attempts');

test('a username and a password are enough to create a secret, which its owner finds in their list', function () use ($program, $http, $user, $pass) {
    $res = $program($user, $pass);
    assert_eq(201, $res->status, 'created');
    $large = ['payload' => sealed_payload(['ct' => str_repeat('C', 100_000)])];
    assert_eq(201, $program($user, $pass, [], $large)->status, 'a large one too, being encrypted');
    assert_eq([], preg_grep('/^stashbin=/', $res->headerAll('Set-Cookie')), 'no session opened');
    $id = $res->json()['id'];
    assert_contains($id, $http->get('/secrets.php')->body, 'listed for this account');
    assert_eq(200, $http->get("/api.php?id=$id")->status, 'readable by its link');
});

test('wrong credentials create nothing, whatever is wrong with them (401)', function () use ($program, $user, $forgive) {
    $forgive();
    $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn();
    $before = $count();
    foreach ([[$user, 'wrong'], ['nobody', 'wrong'], [$user, ''], ['', '']] as [$name, $password]) {
        $res = $program($name, $password);
        assert_eq(401, $res->status, 'refused');
        assert_eq('bad_credentials', $res->json()['code'], 'stable code');
        assert_contains('Basic realm=', (string) $res->header('WWW-Authenticate'), 'the scheme is named');
    }
    assert_eq($before, $count(), 'nothing created');
    $forgive();
});

test('a disabled account creates nothing either', function () use ($program, $forgive) {
    $id = create_account('robot', password_hash('robotpassword', PASSWORD_DEFAULT));
    assert_eq(201, $program('robot', 'robotpassword')->status, 'while it is open');
    change_account($id, 'disable');
    assert_eq(401, $program('robot', 'robotpassword')->status, 'once it is closed');
    delete_account($id);
    $forgive();
});

test('guessing through the API and through the form is counted together (429)', function () use ($program, $base, $user, $pass, $forgive) {
    $forgive();
    for ($i = 0; $i < config()['login_max_failures']; $i++) {
        $program($user, 'wrong');
    }
    $res = $program($user, $pass);
    assert_eq(429, $res->status, 'refused, even with the right password');
    assert_eq('throttled', $res->json()['code'], 'stable code');
    assert_eq((string) config()['login_window'], $res->header('Retry-After'), 'and for how long');
    assert_eq(429, (new Http($base))->attemptLogin($user, $pass)->status, 'the form is closed too');
    $forgive();
});

test('what another site could have a browser send is refused (415)', function () use ($program, $user, $pass) {
    // A browser remembers Basic credentials and adds them by itself. JSON is
    // what it will not send elsewhere without asking, and nothing here says yes.
    foreach (['text/plain', 'application/x-www-form-urlencoded', 'text/plain; x=application/json'] as $type) {
        $res = $program($user, $pass, ['Content-Type' => $type]);
        assert_eq(415, $res->status, $type);
        assert_eq('json_expected', $res->json()['code'], 'stable code');
    }
    assert_eq(201, $program($user, $pass, ['Content-Type' => 'Application/JSON; charset=utf-8'])->status, 'however JSON is written');
});

test('credentials meant for the web server do not disturb a signed-in browser', function () use ($http, $token) {
    // A site behind a Basic password of its own: the browser sends it everywhere.
    $body = json_encode(['payload' => sealed_payload()]);
    $sent = static fn (string $csrf): Response => $http->post('/api.php', $body, [
        'Content-Type' => 'application/json',
        'X-CSRF-Token' => $csrf,
        'Authorization' => 'Basic ' . base64_encode('site:password'),
    ]);
    assert_eq(201, $sent($token)->status, 'the session decides');
    assert_eq(403, $sent('wrong')->status, 'and its token is still required');
});

test('a browser is never shown a password dialog, a program is told what to send', function () use ($base) {
    $refused = static fn (array $headers): Response => (new Http($base))->post('/api.php', '{}', $headers);
    assert_eq(null, $refused(['X-CSRF-Token' => 'stale'])->header('WWW-Authenticate'), 'our own page, signed out');
    assert_contains('Basic', (string) $refused([])->header('WWW-Authenticate'), 'anything else');
});

test('credentials open nothing but the creation of a secret', function () use ($base, $user, $pass) {
    $auth = ['Authorization' => 'Basic ' . base64_encode("$user:$pass")];
    foreach (['secrets', 'account', 'admin', 'users', 'invitations', 'index'] as $page) {
        assert_eq(302, (new Http($base))->request('GET', "/$page.php", null, $auth)->status, "$page.php stays closed");
    }
});

// ---------------------------------------------------------------------------
group('Creation by a program — clients/stash.php');

// @return array{int,string} exit code, and everything it printed
$client = static fn (array $arguments, string $secret, array $env = []): array => run_cli('../clients/stash.php', $arguments, $secret, $env + [
    'STASHBIN_URL' => $base,
    'STASHBIN_USER' => $user,
    'STASHBIN_PASS' => $pass,
]);

$bytes = static fn (string $text): string => (string) base64_decode(strtr($text, '-_', '+/'));

// What the API answers to whoever holds the link, as the client writes it.
$ask = static fn (string $id, string $urlKey): array => $http->request(
    'GET', "/api.php?id=$id&v=3", null, ['X-Link-Proof' => link_proof($bytes($urlKey))]
)->json();

// What a reader holding the key gets out of a payload: the header, then the bytes.
$opened = static function (array $payload, string $urlKey, string $password = '') use ($bytes): array {
    $key = hash_pbkdf2('sha256', $bytes($urlKey) . $password, $bytes($payload['salt']), $payload['iter'], 32, true);
    $sealed = $bytes($payload['ct']);
    $plain = (string) openssl_decrypt(
        substr($sealed, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $bytes($payload['iv']), substr($sealed, -16), 'stashbin:3'
    );
    $length = unpack('N', $plain)[1];
    return [json_decode(substr($plain, 4, $length), true), substr($plain, 4 + $length)];
};

// The other direction, on the very same vector, is in browser/attachment.mjs.
test('stash.php leaves out the mark Windows puts before a text', function () use ($client) {
    $sealed = static fn (string $text): int => preg_match('/"ct":\s*"([^"]+)"/', $client(['--encrypt'], $text)[1], $m) ? strlen($m[1]) : 0;
    assert_true($sealed('hunter2') > 0, 'encrypted');
    assert_eq($sealed('hunter2'), $sealed("\u{FEFF}hunter2"), 'the same length, so nothing more');
});

test('the client encrypts exactly as the browser does', function () use ($bytes) {
    require_once ROOT . '/clients/stash.php';
    $vector = json_decode((string) file_get_contents(ROOT . '/tests/vector-files.json'), true);
    assert_eq($vector['payload'], encrypt(
        $vector['text'],
        array_map(static fn (array $file): array => ['name' => $file['name'], 'bytes' => base64_decode($file['base64'])], $vector['files']),
        $vector['password'],
        $bytes($vector['urlKey']),
        $bytes($vector['payload']['salt']),
        $bytes($vector['payload']['iv'])
    ), 'same bytes for the same random values');
    assert_eq($vector['linkProof'], proof_of_link($bytes($vector['urlKey'])), 'and the same proof of the link');
});

test('the client attaches files, with or without a text, and tells the server nothing of them', function () use ($client, $ask, $opened) {
    $dir = sys_get_temp_dir() . '/stashbin-client-' . getmypid();
    mkdir($dir);
    file_put_contents("$dir/été.txt", 'first');
    file_put_contents("$dir/b.bin", "\0\xff\r\n");
    file_put_contents("$dir/empty", '');
    // The largest a page would take, within the memory PHP gives by default.
    file_put_contents("$dir/large", str_repeat('x', 10 * 1024 ** 2));

    $sent = static function (array $files, string $text) use ($client, $ask, $opened, $dir): array {
        [$code, $printed] = $client([...array_map(static fn (string $f): string => "--file=$dir/$f", $files), ...($text === '' || $files === [] ? [] : ['--stdin'])], $text);
        assert_eq(0, $code, $printed);
        assert_eq(1, preg_match('/id=([\w-]+)#([\w-]+)/', $printed, $m), $printed);
        $payload = $ask($m[1], $m[2])['payload'];
        assert_eq(['v', 'iv', 'salt', 'iter', 'pwd', 'ct'], array_keys($payload), 'no field that would tell');
        return $opened($payload, $m[2]);
    };
    assert_eq(
        [['text' => 'a word', 'files' => [['name' => 'été.txt', 'size' => 5], ['name' => 'b.bin', 'size' => 4]]], "first\0\xff\r\n"],
        $sent(['été.txt', 'b.bin'], 'a word'),
        'under their own names, without the folder'
    );
    assert_eq([['text' => 'a word', 'files' => []], ''], $sent([], 'a word'), 'the same format without any');
    [$header, $content] = $sent(['large'], '');
    assert_eq(['', 10 * 1024 ** 2], [$header['text'], strlen($content)], 'ten megabytes, and no text');

    foreach (['Could not read' => ["--file=$dir/missing"], 'Could not read the file' => ["--file=$dir"], 'is empty' => ["--file=$dir/empty"],
        '50 at most' => array_fill(0, 51, "--file=$dir/b.bin"), '--stdin' => ["--file=$dir/b.bin"]] as $reason => $arguments) {
        [$code, $printed] = $client($arguments, 'x');
        assert_eq(1, $code, "$reason: exit code");
        assert_contains($reason, $printed, 'the reason');
    }
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
});

test('the client prints a working link, and never sends the key', function () use ($client, $ask, $opened) {
    [$code, $printed] = $client(['--expire=1d', '--burn', '--json'], "s3cret\n", ['STASHBIN_SECRET_PASS' => 'shared']);
    assert_eq(0, $code, $printed);
    $links = json_decode($printed, true);
    assert_matches('~/view\.php\?id=[\w-]{16}#[\w-]{43}$~', $links['link'], 'the reading link');
    assert_matches('~/delete\.php\?id=[\w-]{16}#[\w-]{24}$~', $links['delete_link'], 'the deletion link');

    [$before, $urlKey] = explode('#', $links['link']);
    $id = substr($before, -16);
    $row = find_paste($id);
    assert_not_contains($urlKey, json_encode($row), 'the key is not in the database');
    assert_true(abs($row['expires'] - time() - 86400) < 30, 'the lifetime asked for');

    $answer = $ask($id, $urlKey);
    assert_eq(true, $answer['burn'], 'single use');
    $payload = $answer['payload'];
    assert_eq(1, $payload['pwd'], 'the reader will be asked for the password');
    assert_eq("s3cret\n", $opened($payload, $urlKey, 'shared')[0]['text'], 'the text, to the byte');
});

test('a secret whose link was lost on its way is found again, not created twice', function () use ($client, $ask, $base, $opened) {
    // Stands in front of the instance: the first answer is lost, cut short, or
    // replaced by the error page of a proxy; the next one is not.
    $relay = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $instead = ['lost' => '', 'cut' => "HTTP/1.1 201 Created\r\nContent-Length: 500\r\n\r\n{\"id\":", 'proxy' => "HTTP/1.1 504 Gateway Timeout\r\nContent-Length: 12\r\n\r\n<h1>504</h1>"][$argv[2]];
        foreach ([true, false] as $lose) {
            $from = stream_socket_accept($server, 30);
            $request = '';
            while (!preg_match('/\r\nContent-Length: (\d+)/i', $request, $m) || strlen(explode("\r\n\r\n", $request, 2)[1] ?? '') < $m[1]) {
                $request .= fread($from, 65536);
            }
            $to = stream_socket_client('tcp://' . $argv[1]);
            fwrite($to, preg_replace('/\r\nConnection: [^\r]*/i', '', $request, 1));
            $answer = '';
            while (!preg_match('/\{.*\}/s', $answer) && !feof($to)) {
                $answer .= fread($to, 65536);
            }
            preg_match('/"id":"([^"]+)"/', $answer, $m);
            echo $m[1], "\n";
            fwrite($from, $lose ? $instead : $answer);
            fclose($from);
            fclose($to);
        }
        PHP;
    $where = parse_url($base);
    foreach (['lost', 'cut', 'proxy'] as $how) {
        $process = proc_open([PHP_BINARY, '-r', $relay, '--', $where['host'] . ':' . ($where['port'] ?? 80), $how], [1 => ['pipe', 'w']], $pipes);
        [$code, $printed] = $client([], 's3cret', ['STASHBIN_URL' => 'http://' . trim((string) fgets($pipes[1]))]);
        // Before reading what the relay says of a second request it may never get.
        proc_terminate($process);
        $ids = [trim((string) fgets($pipes[1])), trim((string) fgets($pipes[1]))];
        proc_close($process);
        assert_eq(0, $code, "$how: $printed");
        assert_eq($ids[0], $ids[1], "$how: one secret");
        assert_eq(1, preg_match("/id=$ids[0]#([\w-]+)/", $printed, $m), $printed);
        assert_eq('s3cret', $opened($ask($ids[0], $m[1])['payload'], $m[1])[0]['text'], "$how: and the link opens it");
    }
});

test('the client does not insist when it is refused: a wrong password counts once', function () use ($client, $forgive, $user) {
    $forgive();
    assert_contains('Refused (HTTP 401)', $client([], 'x', ['STASHBIN_PASS' => 'wrong'])[1], 'refused');
    $count = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE bucket = ?');
    $count->execute([array_keys(login_buckets($user, null))[1]]);
    assert_eq(1, (int) $count->fetchColumn(), 'one failed sign-in');
    $forgive();
});

test('the client can allow a number of reads', function () use ($client, $http) {
    [$code, $printed] = $client(['--reads=2'], 's3cret');
    assert_eq(0, $code, $printed);
    preg_match('/id=([\w-]+)/', $printed, $m);
    assert_eq(2, $http->get("/api.php?id=$m[1]&meta=1")->json()['left'], 'as asked');
    foreach (['--reads=0', '--reads=two', '--reads='] as $wrong) {
        assert_true($client([$wrong], 's3cret')[0] !== 0, "refused: $wrong");
    }
});

test('the client can make up the password, and gives it with the link', function () use ($client) {
    [$code, $printed] = $client(['--generate=24', '--json'], 's3cret');
    assert_eq(0, $code, $printed);
    $given = json_decode($printed, true);
    assert_eq(['link', 'delete_link', 'password'], array_keys($given ?? []), $printed);
    assert_matches('/^(?=.*[a-z])(?=.*[A-Z])(?=.*[2-9])[a-zA-Z2-9]{24}$/', $given['password'], 'of each kind');
    assert_eq(1, (int) find_paste(substr(explode('?id=', $given['link'])[1], 0, 16))['pwd'], 'and the secret has it');
    [$code, $printed] = $client(['--generate', '12'], 's3cret');
    assert_matches('/^Password, .*: [a-zA-Z2-9]{12}$/m', $printed, 'said beside the link');
    foreach ([[['--generate=11'], []], [['--generate=65'], []], [['--generate=20'], ['STASHBIN_SECRET_PASS' => 'mine']], [['--generate=20', '--encrypt'], []]] as [$options, $env]) {
        [$code, $printed] = $client($options, 'x', $env);
        assert_true($code === 1 && str_contains($printed, '--generate'), implode(' ', $options) . ": $printed");
    }
});

test('a secret typed in a terminal is what was typed, without the Enter that ends it', function () use ($base, $user, $pass, $ask, $opened) {
    $typed = (string) shell_exec(sprintf(
        "(sleep 1; printf 'pa55word\\n'; sleep 0.5; printf '\\004'; sleep 2) | STASHBIN_URL=%s STASHBIN_USER=%s STASHBIN_PASS=%s script -qec %s /dev/null",
        escapeshellarg($base), escapeshellarg($user), escapeshellarg($pass),
        escapeshellarg('stty cols 40; ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT . '/clients/stash.php'))
    ));
    assert_eq(1, preg_match('/id=([\w-]{16})#([\w-]{43})/', $typed, $m), $typed);
    assert_eq('pa55word', $opened($ask($m[1], $m[2])['payload'], $m[2])[0]['text'], 'nothing more');
});

test('the client says what is wrong, and never shows the secret', function () use ($client) {
    $run = static function (string $options, array $env = []): string {
        $command = escapeshellarg(PHP_BINARY) . " $options " . escapeshellarg(ROOT . '/clients/stash.php');
        $process = proc_open("printf topsecret | $command 2>&1", [1 => ['pipe', 'w']], $pipes, null, $env + ['STASHBIN_SECRET_PASS' => 'mypassword'] + getenv());
        return stream_get_contents($pipes[1]) . proc_close($process);
    };
    $without = $run('-d disable_functions=openssl_encrypt', ['STASHBIN_URL' => 'https://example.invalid']);
    assert_contains('"openssl" extension', $without, 'what to install');
    // Anything that was not foreseen.
    $broken = $run('-d disable_functions=random_bytes', ['STASHBIN_URL' => 'https://example.invalid']);
    assert_contains('random_bytes', $broken, 'an error nobody expected');
    foreach ([$without, $broken] as $said) {
        assert_true(!str_contains($said, 'topsecret') && !str_contains($said, 'mypassword') && str_ends_with($said, '1'), $said);
    }
    [$code, $printed] = $client([], 'x', ['STASHBIN_URL' => 'http://127.0.0.1:9']);
    assert_contains('refused', strtolower($printed), 'why it could not be reached');
    [, $printed] = $client([], 'x', ['STASHBIN_URL' => "HTTPS://127.0.0.1:9\n"]);
    assert_contains('Could not reach', $printed, 'an address however it is written');
});

test('the client takes a date with its zone, and explains itself', function () use ($client) {
    [$code, $printed] = $client(['--expire', '2099-01-31T18:00+01:00', '--reads', '3'], 's3cret');
    assert_eq(0, $code, $printed);
    preg_match('/id=([\w-]+)/', $printed, $m);
    assert_eq([gmmktime(17, 0, 0, 1, 31, 2099), 3], [find_paste($m[1])['expires'], find_paste($m[1])['reads_left']], 'the instant, wherever this runs');
    [$code, $printed] = $client(['--help'], '');
    assert_eq(0, $code, 'asking for help is not an error');
    assert_contains('--expire=WHEN', $printed, 'the options');
    assert_not_contains('<?php', $printed, 'and not the code');
});

test('in a terminal the link comes with its QR code, and a program gets the link alone', function () use ($client, $base, $user, $pass) {
    // tests/browser/clients.mjs reads these very codes back.
    foreach (json_decode((string) file_get_contents(ROOT . '/tests/vector-qr.json'), true) as $vector) {
        assert_eq($vector['lines'], qr_lines($vector['text']), 'the same code as the other clients');
    }
    assert_eq([], qr_lines(str_repeat('x', 272)), 'none when it would not fit');

    [, $printed] = $client([], 'x');
    assert_matches('~^\S+#[\w-]{43}\n$~', $printed, 'one line for a program');
    $command = 'printf x | ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT . '/clients/stash.php');
    $shown = static fn (int $columns, string $options): string => (string) shell_exec(sprintf(
        'STASHBIN_URL=%s STASHBIN_USER=%s STASHBIN_PASS=%s script -qec %s /dev/null </dev/null',
        escapeshellarg($base), escapeshellarg($user), escapeshellarg($pass), escapeshellarg("stty cols $columns rows 40; $command $options")
    ));
    $seen = $shown(100, '');
    assert_eq(1, preg_match('~http\S+#[\w-]{43}~', $seen, $m), $seen);
    foreach (qr_lines($m[0]) as $line) {
        assert_contains($line, $seen, 'the code of that link');
    }
    assert_not_contains("\u{2588}", $shown(40, ''), 'none in a terminal too narrow for it');
    assert_not_contains("\u{2588}", $shown(100, '--json'), 'nor in JSON');
});

test('the client can encrypt without sending, for curl to send', function () use ($program, $user, $pass, $opened) {
    // No address: nothing can have been sent.
    $process = proc_open(
        [PHP_BINARY, ROOT . '/clients/stash.php', '--encrypt', '--burn', '--expire=1h'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        null,
        ['STASHBIN_URL' => '', 'STASHBIN_USER' => '', 'STASHBIN_PASS' => ''] + getenv()
    );
    fwrite($pipes[0], 's3cret');
    fclose($pipes[0]);
    [$request, $urlKey] = [stream_get_contents($pipes[1]), trim(stream_get_contents($pipes[2]))];
    assert_eq(0, proc_close($process), $urlKey);
    assert_matches('/^[\w-]{43}$/', $urlKey, 'the key, alone on the error output');
    assert_not_contains($urlKey, $request, 'and not in what curl will send');
    $body = json_decode($request, true);
    assert_eq(0, $body['payload']['pwd'], 'no password: the reader must not be asked for one');
    assert_eq([true, '1h'], [$body['burn'], $body['expire']], 'the options');
    $answer = $program($user, $pass, [], $body);
    assert_eq(201, $answer->status, 'accepted as it is');
    assert_eq($answer->json(), $program($user, $pass, [], $body)->json(), 'and curl may send it again: still one secret');
    assert_eq('s3cret', $opened($body['payload'], $urlKey)[0]['text'], 'and the key opens it');
});

test('the client says why it failed, and fails', function () use ($client, $forgive) {
    foreach ([
        'Refused (HTTP 401)' => [[], 'x', ['STASHBIN_PASS' => 'wrong']],
        'Refused (HTTP 400)' => [['--expire=someday'], 'x', []],
        'Unknown option' => [['--brun'], 'x', []],
        'from 1 to 100' => [['--reads=1000'], 'x', []],
        'needs a value' => [['--reads'], 'x', []],
        'choose among: 1h' => [['--expire=2h'], 'x', []],
        'time and zone' => [['--expire=2027-01-31'], 'x', []],
        '2027-01-31T18:00+01:00' => [['--expire=2099-02-31T18:00Z'], 'x', []],
        'no token has' => [[], 'x', ['STASHBIN_TOKEN' => "stash_a\nX: y"]],
        'standard input' => [[], '', []],
        'https://' => [[], 'x', ['STASHBIN_URL' => 'http://127.0.0.1.example.org']],
        'Could not reach' => [[], 'x', ['STASHBIN_URL' => 'http://127.0.0.1:9']],
    ] as $reason => $call) {
        [$code, $printed] = $client(...$call);
        assert_eq(1, $code, "$reason: exit code");
        assert_contains($reason, $printed, 'the reason');
    }
    $forgive();
});
