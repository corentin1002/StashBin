<?php
// Signing in, sessions, and guessing passwords.
declare(strict_types=1);

group('Session and authentication');

// The French literals asserted below are the interface strings themselves: the
// HTTP client of lib.php requests Accept-Language: fr, so that the labels these
// tests expect do not depend on the server's fallback.

test('the shipped configuration requires authentication', function () {
    // Opening up is an explicit choice made by the operator: the repository
    // must never ship with creation available to everyone.
    assert_eq(true, config()['auth'], '"auth" key set to true in config.php');
});

test('the session cookie is HttpOnly and SameSite', function () use ($base) {
    $anon = new Http($base);
    $cookies = $anon->get('/login.php')->headerAll('Set-Cookie');
    assert_true($cookies !== [], 'a session cookie is issued');
    $c = implode(' ', $cookies);
    assert_contains('HttpOnly', $c, 'unreachable from JavaScript');
    assert_contains('SameSite=Lax', $c, 'protected against cross-site requests');
    assert_contains('path=/', strtolower($c), 'explicit scope');
});

test('a wrong password opens no session', function () use ($base, $user) {
    $anon = new Http($base);
    $page = $anon->get('/login.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $res = $anon->post('/login.php', ['csrf' => $m[1], 'username' => $user, 'password' => 'wrong']);
    assert_eq(200, $res->status, 'back to the form, no redirect');
    assert_contains('Identifiants incorrects', $res->body, 'failure message shown');
    assert_eq(302, $anon->get('/index.php')->status, 'access to creation still refused');
});

test('a nonexistent account is rejected exactly like a wrong password', function () use ($base) {
    $anon = new Http($base);
    $page = $anon->get('/login.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $res = $anon->post('/login.php', ['csrf' => $m[1], 'username' => 'nobody', 'password' => 'x']);
    assert_contains('Identifiants incorrects', $res->body, 'same message: no account enumeration');
});

test('signing in without a CSRF token is refused', function () use ($base, $user, $pass) {
    $anon = new Http($base);
    $anon->get('/login.php');
    $res = $anon->post('/login.php', ['username' => $user, 'password' => $pass]);
    assert_contains('Session expirée', $res->body, 'form rejected without a token');
    assert_eq(302, $anon->get('/index.php')->status, 'no session opened');
});

test('the session identifier changes on sign-in (anti-fixation)', function () use ($base, $user, $pass) {
    $anon = new Http($base);
    $before = $anon->get('/login.php')->header('Set-Cookie');
    preg_match('/stashbin=([^;]+)/', (string) $before, $m1);
    preg_match('/name="csrf" value="([^"]+)"/', $anon->get('/login.php')->body, $mc);
    $res = $anon->post('/login.php', ['csrf' => $mc[1], 'username' => $user, 'password' => $pass]);
    preg_match('/stashbin=([^;]+)/', (string) $res->header('Set-Cookie'), $m2);
    assert_true(isset($m1[1], $m2[1]), 'two session identifiers observed');
    assert_true($m1[1] !== $m2[1], 'identifier regenerated after authentication');
});

test('the CSRF token changes on sign-in too', function () use ($base, $user, $pass) {
    $anon = new Http($base);
    preg_match('/name="csrf" value="([^"]+)"/', $anon->get('/login.php')->body, $m);
    $after = $anon->login($user, $pass);
    assert_true($m[1] !== $after, 'a token planted before is worth nothing after');
});

test('changing a password closes the sessions opened with the old one', function () use ($base) {
    $name = 'change-de-mot-de-passe';
    $set = static fn (string $password) => db()->prepare('UPDATE users SET pass_hash = ? WHERE username = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $name]);
    db()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')->execute([$name, 'x', time()]);
    $set('the old password');

    $thief = new Http($base);
    $csrf = $thief->login($name, 'the old password');
    assert_eq(200, $thief->get('/index.php')->status, 'session open');

    $set('the new password');
    assert_eq(302, $thief->get('/index.php')->status, 'the pages no longer know it');
    assert_eq(401, $thief->createSecret([], $csrf)->status, 'nor does the API');

    $owner = new Http($base);
    $owner->login($name, 'the new password');
    assert_eq(200, $owner->get('/index.php')->status, 'the new password opens a session as usual');
    db()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    assert_eq(302, $owner->get('/index.php')->status, 'and a deleted account has none');
});

test('signing out closes the session', function () use ($base, $user, $pass) {
    $c = new Http($base);
    $c->login($user, $pass);
    assert_eq(200, $c->get('/index.php')->status, 'session open');
    $c->post('/logout.php', ['csrf' => $c->csrfToken()]);
    assert_eq(302, $c->get('/index.php')->status, 'session closed');
});

test('nobody can be signed out by a link, or by another site', function () use ($base, $user, $pass) {
    $c = new Http($base);
    $c->login($user, $pass);
    $c->get('/logout.php');
    assert_eq(200, $c->get('/index.php')->status, 'following a link changes nothing');
    $c->post('/logout.php', ['csrf' => str_repeat('0', 64)]);
    assert_eq(200, $c->get('/index.php')->status, 'nor does a form without the right token');
});

$forgive = static fn () => db()->exec('DELETE FROM login_attempts');

test('an address that keeps failing is turned away, even with the right password', function () use ($base, $user, $pass, $forgive) {
    $forgive();
    $anon = new Http($base);
    $max = config()['login_max_failures'];
    // The account changes every time: it is the address that is counted here.
    for ($i = 0; $i < $max; $i++) {
        assert_eq(200, $anon->attemptLogin("guess-$i", 'wrong')->status, "failure $i is answered normally");
    }
    // The best of three: a busy machine slows one down, a sleep() slows them all.
    $elapsed = INF;
    for ($i = 0; $i < 3; $i++) {
        $start = microtime(true);
        $res = $anon->attemptLogin($user, $pass);
        $elapsed = min($elapsed, microtime(true) - $start);
    }
    assert_eq(429, $res->status, 'the next one is refused unread');
    assert_contains('Trop de tentatives', $res->body, 'and says why');
    assert_eq((string) config()['login_window'], $res->header('Retry-After'), 'and for how long');
    assert_eq(302, $anon->get('/index.php')->status, 'no session was opened');
    // Waiting would hold a PHP process, which is what took the site down.
    assert_true($elapsed < 0.9, sprintf('answered at once, not after a delay (%.2fs)', $elapsed));

    // Knocking on the closed door must not keep it closed.
    $rows = (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    $anon->attemptLogin($user, $pass);
    assert_eq($rows, (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(), 'refusals are not counted');

    db()->prepare('UPDATE login_attempts SET at = ?')->execute([time() - config()['login_window'] - 1]);
    assert_eq(302, $anon->attemptLogin($user, $pass)->status, 'the door reopens once the window has passed');
    $forgive();
});

test('an account guessed at from many addresses is closed as well', function () use ($base, $user, $pass, $forgive) {
    $forgive();
    $bucket = array_keys(login_buckets($user, null))[1];
    $seed = db()->prepare('INSERT INTO login_attempts (bucket, at) VALUES (?, ?)');
    for ($i = 0; $i < config()['login_max_failures_account']; $i++) {
        $seed->execute([$bucket, time()]);
    }
    assert_eq(429, (new Http($base))->attemptLogin($user, $pass)->status, 'refused from an address with a clean record');
    $forgive();
});

test('signing in is not a failure, and forgives none', function () use ($base, $user, $pass, $forgive) {
    // Otherwise anyone with an account of their own could reset the count
    // between two guesses at somebody else's.
    $forgive();
    (new Http($base))->attemptLogin('somebody-else', 'wrong');
    $before = (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    assert_eq(302, (new Http($base))->attemptLogin($user, $pass)->status, 'signed in');
    assert_eq($before, (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(), 'the count did not move');
    $forgive();
});

test('simultaneous guesses do not slip past the limit together', function () use ($base, $user, $pass, $forgive) {
    $forgive();
    $max = config()['login_max_failures'];
    $statuses = Http::parallelLogins($base, $max + 10);
    assert_true(count(array_keys($statuses, 200, true)) <= $max, 'no more answers than failures allowed');
    assert_eq([], array_values(array_diff($statuses, [200, 429])), 'and no crash among them');
    $forgive();
});

test('what is typed as a username is not kept in the clear', function () use ($base, $forgive) {
    // People type their password there.
    $forgive();
    (new Http($base))->attemptLogin('my-password-by-mistake', 'x');
    $kept = json_encode(db()->query('SELECT * FROM login_attempts')->fetchAll());
    assert_not_contains('my-password-by-mistake', $kept, 'only a digest is stored');
    $forgive();
});

test('the creation page is unreachable without a session', function () use ($base) {
    $anon = new Http($base);
    $res = $anon->get('/index.php');
    assert_eq(302, $res->status, 'redirect');
    assert_contains('login.php', (string) $res->header('Location'), 'to the sign-in page');
});
