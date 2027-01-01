<?php
// What the web server lets out, and the headers it sends.
declare(strict_types=1);

group('Nothing outside public/ is served');

// PHP files are executed, not shown: looking for their source in the answer
// would prove nothing. What counts is that the server finds nothing there.
test('nothing of the project outside public/ can be requested', function () use ($http) {
    foreach (['config.php', 'src/bootstrap.php', 'bin/user.php', 'data/stashbin.sqlite', 'README.md', 'docs/API.md', 'tests/lib.php'] as $file) {
        foreach (["/$file", "/../$file", "/..%2f$file"] as $path) {
            $res = $http->request('GET', $path, rawPath: true);
            assert_true($res->status >= 400, "\"$path\" unreachable (HTTP {$res->status})");
        }
    }
});

test('a file sent the usual way is taken nowhere', function () use ($http) {
    // Ours leave encrypted, by the script: the browser itself must have nothing
    // to send, and the server nothing that would pick up what a stranger sends.
    preg_match('/<input type="file"[^>]*>/', $http->get('/index.php')->body, $field);
    assert_not_contains(' name=', $field[0], 'the field has no name to be sent under');
    $body = "--x\r\nContent-Disposition: form-data; name=\"file\"; filename=\"shell.php\"\r\nContent-Type: application/x-php\r\n\r\n<?php echo 1;\r\n--x--\r\n";
    $before = (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn();
    foreach (['/api.php', '/index.php', '/login.php'] as $page) {
        $http->post($page, $body, ['Content-Type' => 'multipart/form-data; boundary=x', 'X-CSRF-Token' => $http->csrfToken()]);
    }
    assert_eq($before, (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn(), 'nothing was created');
    $code = implode('', array_map('file_get_contents', [...glob(ROOT . '/public/*.php'), ...glob(ROOT . '/src/*.php')]));
    assert_true(!str_contains($code, '$_FI' . 'LES') && !str_contains($code, 'move_uploaded_file'), 'no page receives files');
});

// ---------------------------------------------------------------------------
group('Security headers');

test('the content security policy allows this origin and nothing else', function () use ($http) {
    $expected = "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; manifest-src 'self'; "
        . "base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
    foreach (['/login.php', '/index.php', '/view.php', '/about.php', '/manifest.php', '/api.php?id=!!'] as $path) {
        assert_eq($expected, $http->get($path)->header('Content-Security-Policy'), $path);
    }
});

test('the other hardening headers are present', function () use ($http) {
    $res = $http->get('/login.php');
    assert_eq('nosniff', $res->header('X-Content-Type-Options'), 'no type sniffing');
    assert_eq('no-referrer', $res->header('Referrer-Policy'), 'no referrer sent');
});

test('a script is never used again without asking', function () use ($http) {
    foreach (['js/view.js', 'js/content.js', 'style.css'] as $asset) {
        $res = $http->get("/assets/$asset");
        assert_eq([200, 'no-cache'], [$res->status, $res->header('Cache-Control')], $asset);
    }
});

test('nothing PHP serves may be kept in a cache', function () use ($http) {
    // The API's body is the ciphertext itself: cached, it outlives a burnt
    // secret in the reader's own disk. The inventory carries the addresses of
    // everyone who opened a link. Neither is worth keeping anywhere.
    $token = $http->csrfToken();
    $id = $http->createSecret([], $token)->json()['id'];
    foreach (['/api.php?id=' . $id, '/delete.php?id=' . $id, '/secrets.php', '/index.php', '/login.php'] as $path) {
        $res = $http->get($path);
        assert_contains('no-store', (string) $res->header('Cache-Control'), "$path may not be stored");
    }
});

test('a crash is a 500 that says nothing about the server', function () {
    // A directory where the database should be: opening it fails.
    with_instance(['STASHBIN_DB' => '/tmp', 'STASHBIN_DB_DRIVER' => 'sqlite'], static function (string $base): void {
        foreach (['/login.php' => 'text/plain', '/api.php?id=aaaaaaaaaaaa' => 'application/json'] as $path => $type) {
            $res = (new Http($base))->get($path);
            assert_eq(500, $res->status, "$path: not a success");
            assert_contains($type, (string) $res->header('Content-Type'), "$path: in the form its caller reads");
            assert_not_contains('/tmp', $res->body, "$path: no path");
        }
        assert_eq('internal_error', $res->json()['code'] ?? null, 'stable code');
    });
});

test('a crash never writes a password to the log', function () {
    $process = proc_open(
        [PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-r', 'require $argv[1]; try { sign_in("alice", "hunter2hunter2"); } catch (Throwable $e) { echo $e; }', '--', ROOT . '/src/bootstrap.php'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        ['STASHBIN_DB' => '/tmp', 'STASHBIN_DB_DRIVER' => 'sqlite'] + getenv()
    );
    $trace = (string) stream_get_contents($pipes[1]);
    proc_close($process);
    assert_contains('sign_in()', $trace, 'where it happened');
    assert_not_contains('hunter2', $trace, 'not with what');
});

test('plain HTTP leads to HTTPS once an administrator was seen there, and never in circles', function () use ($user, $pass) {
    $noted = static fn (): bool => last_milestone('https') !== null;
    with_instance(['STASHBIN_TRUST_PROXY' => '1'], static function (string $base) use ($user, $pass, $noted): void {
        db()->exec("DELETE FROM milestones WHERE name = 'https'");
        $get = static fn (string $path, array $headers = []): Response => (new Http($base))->request('GET', $path, null, $headers + ['Host' => 'stash.example:8080']);
        $path = '/view.php?id=abcdefghijkl';
        $over = ['X-Forwarded-Proto' => 'https'];
        assert_eq(200, $get($path)->status, 'before that, the site stays reachable');
        // Some proxies pass on what the visitor wrote.
        foreach (['/login.php', $path, '/admin.php'] as $page) {
            $get($page, $over);
        }
        assert_eq([false, 200], [$noted(), $get($path)->status], 'a stranger who claims HTTPS changes nothing for the others');

        $admin = new Http($base);
        $admin->login($user, $pass);
        assert_eq(false, $noted(), 'nor does an administrator on plain HTTP');
        preg_match('/name="csrf" value="([^"]+)"/', $admin->request('GET', '/login.php', null, $over)->body, $m);
        $admin->post('/login.php', ['csrf' => $m[1], 'username' => $user, 'password' => $pass], $over);
        $admin->request('GET', '/about.php', null, $over);
        assert_true($noted(), 'one who is on HTTPS does');
        $res = $get($path);
        assert_eq([302, "https://stash.example$path"], [$res->status, $res->header('Location')], 'the same page, over HTTPS');
        $cookie = (string) $res->header('Set-Cookie');
        assert_matches('/^stashbin_https=1;.*secure/i', $cookie, 'with what a browser keeps only on HTTPS');
        assert_eq(1, count($res->headerAll('Set-Cookie')), 'and no session sent in the clear');
        assert_eq(200, $get($path, ['Host' => '127.0.0.1:8099'])->status, 'the machine itself needs none');
        $sent = ['Host' => 'stash.example', 'Content-Type' => 'application/json', 'Authorization' => 'Basic ' . base64_encode("$user:$pass")];
        $res = (new Http($base))->post('/api.php', '{}', $sent);
        assert_eq([403, 'https_required'], [$res->status, $res->json()['code']], 'a program is told');

        // The proxy stops saying so, or the database moved behind one that never did.
        $back = ['Cookie' => 'stashbin_https=1'];
        assert_eq(200, $get($path, $back)->status, 'a browser that was on HTTPS already is not sent round');
        assert_true($noted(), 'which a stranger can only claim for themselves');
        $session = (string) preg_replace('/;.*/', '', (string) (new Http($base))->attemptLogin($user, $pass)->header('Set-Cookie'));
        assert_eq(200, $get('/admin.php', ['Cookie' => "$session; stashbin_https=1"])->status, 'the administration is within reach');
        assert_eq([false, 200], [$noted(), $get($path)->status], 'and that visit settles it for everybody');
    });
    with_instance(['STASHBIN_TRUST_PROXY' => null], static function (string $base): void {
        milestone('https');
        $res = (new Http($base))->request('GET', '/login.php', null, ['Host' => 'stash.example', 'X-Forwarded-Proto' => 'https']);
        assert_eq(200, $res->status, 'an undeclared proxy already on HTTPS is not sent round');
    });
    with_instance(['STASHBIN_PUBLIC_URL' => 'https://example.org:8443/stash'], static function (string $base): void {
        $res = (new Http($base))->request('GET', '/view.php?id=abcdefghijkl', null, ['Host' => 'inside']);
        assert_eq('https://example.org:8443/stash/view.php?id=abcdefghijkl', $res->header('Location'), 'to the address of the site, when it is set');
    });
    db()->exec("DELETE FROM milestones WHERE name = 'https'");
});

test('behind a declared proxy, the cookie is Secure and the reader is the one it names', function () use ($http, $user, $pass) {
    $forwarded = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.7, 203.0.113.9'];
    $id = $http->createSecret()->json()['id'];
    $seen = static function (Http $client) use ($id, $forwarded): array {
        $cookie = (string) $client->request('GET', '/login.php', null, $forwarded)->header('Set-Cookie');
        $client->request('GET', "/api.php?id=$id", null, $forwarded);
        $ip = db()->query('SELECT ip FROM paste_reads WHERE paste_id = ' . db()->quote($id) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        return [str_contains(strtolower($cookie), 'secure'), $ip];
    };
    with_instance(['STASHBIN_TRUST_PROXY' => '1'], static function (string $base) use ($seen, $user, $pass): void {
        assert_eq([true, '203.0.113.9'], $seen(new Http($base)), 'declared');
        $admin = new Http($base);
        $admin->login($user, $pass);
        $page = $admin->request('GET', '/admin.php', null, ['X-Forwarded-For' => '203.0.113.9'])->body;
        assert_matches('/vue d’ici\x{A0}: 203\.0\.113\.9\./u', $page, 'which an administrator can check');
    });
    with_instance(['STASHBIN_TRUST_PROXY' => null], static function (string $base) use ($seen): void {
        assert_eq([false, '127.0.0.1'], $seen(new Http($base)), 'undeclared: nobody chooses their own address');
    });
});
