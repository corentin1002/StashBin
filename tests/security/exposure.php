<?php
// What the web server lets out, and the headers it sends.
declare(strict_types=1);

group('Nothing outside public/ is served');

// PHP files are executed, not shown: looking for their source in the answer
// would prove nothing. What counts is that the server finds nothing there.
test('nothing of the project outside public/ can be requested', function () use ($http) {
    foreach (['config.php', 'src/bootstrap.php', 'bin/user.php', 'data/stashbin.sqlite', 'README.md', 'tests/lib.php'] as $file) {
        foreach (["/$file", "/../$file", "/..%2f$file"] as $path) {
            $res = $http->request('GET', $path, rawPath: true);
            assert_true($res->status >= 400, "\"$path\" unreachable (HTTP {$res->status})");
        }
    }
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
        $res = (new Http($base))->get('/login.php');
        assert_eq(500, $res->status, 'not a success');
        assert_eq('internal_error', $res->json()['code'] ?? null, 'stable code');
        assert_not_contains('/tmp', $res->body, 'no path');
    });
});

test('behind a declared proxy, the cookie is Secure and the reader is the one it names', function () use ($http) {
    $forwarded = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.7, 203.0.113.9'];
    $id = $http->createSecret()->json()['id'];
    $seen = static function (Http $client) use ($id, $forwarded): array {
        $cookie = (string) $client->request('GET', '/login.php', null, $forwarded)->header('Set-Cookie');
        $client->request('GET', "/api.php?id=$id", null, $forwarded);
        $ip = db()->query('SELECT ip FROM paste_reads WHERE paste_id = ' . db()->quote($id) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
        return [str_contains(strtolower($cookie), 'secure'), $ip];
    };
    with_instance(['STASHBIN_TRUST_PROXY' => '1'], static function (string $base) use ($seen): void {
        assert_eq([true, '203.0.113.9'], $seen(new Http($base)), 'declared');
    });
    with_instance(['STASHBIN_TRUST_PROXY' => null], static function (string $base) use ($seen): void {
        assert_eq([false, '127.0.0.1'], $seen(new Http($base)), 'undeclared: nobody chooses their own address');
    });
});
