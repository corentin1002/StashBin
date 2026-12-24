<?php
// Security regressions: what must never become possible again.
// Every test corresponds to a guarantee the README makes.
declare(strict_types=1);

require __DIR__ . '/lib.php';
require dirname(__DIR__) . '/src/bootstrap.php';

$base = getenv('STASHBIN_URL') ?: 'http://127.0.0.1';
$user = getenv('STASHBIN_USER') ?: 'tester';
$pass = getenv('STASHBIN_PASS') ?: 'testpassword';

$http = new Http($base);
$token = $http->login($user, $pass);

// ---------------------------------------------------------------------------
group('Nothing outside public/ is served');

test('config.php is not reachable', function () use ($http) {
    foreach (['/../config.php', '/config.php', '/..%2fconfig.php'] as $path) {
        $res = $http->request('GET', $path, rawPath: true);
        assert_not_contains('STASHBIN_DB', $res->body, "\"$path\" does not leak the configuration");
    }
});

test('the code in src/ is not reachable', function () use ($http) {
    $res = $http->request('GET', '/../src/bootstrap.php', rawPath: true);
    assert_not_contains('function db(', $res->body, 'bootstrap.php not served');
});

test('the SQLite database cannot be downloaded', function () use ($http) {
    foreach (['/../data/stashbin.sqlite', '/data/stashbin.sqlite'] as $path) {
        $res = $http->request('GET', $path, rawPath: true);
        assert_true($res->status >= 400, "\"$path\" unreachable (HTTP {$res->status})");
    }
});

test('bin/user.php is not exposed', function () use ($http) {
    $res = $http->request('GET', '/../bin/user.php', rawPath: true);
    assert_not_contains('password_hash', $res->body, 'the account management CLI stays offline');
});

// ---------------------------------------------------------------------------
group('Security headers');

test('the content security policy is strict', function () use ($http) {
    $csp = (string) $http->get('/login.php')->header('Content-Security-Policy');
    assert_contains("default-src 'none'", $csp, 'everything refused by default');
    assert_contains("script-src 'self'", $csp, 'scripts limited to the origin');
    assert_contains("frame-ancestors 'none'", $csp, 'framing forbidden');
    assert_contains("base-uri 'none'", $csp, 'base tag neutralised');
    assert_contains("form-action 'self'", $csp, 'form submission limited to the origin');
    assert_not_contains("'unsafe-inline'", $csp, 'no inline script or style allowed');
    assert_not_contains("'unsafe-eval'", $csp, 'eval forbidden');
});

test('the other hardening headers are present', function () use ($http) {
    $res = $http->get('/login.php');
    assert_eq('nosniff', $res->header('X-Content-Type-Options'), 'no type sniffing');
    assert_eq('no-referrer', $res->header('Referrer-Policy'), 'no referrer sent');
});

test('the headers are set on the API too', function () use ($http) {
    $csp = (string) $http->get('/api.php?id=!!')->header('Content-Security-Policy');
    assert_contains("default-src 'none'", $csp, 'API protected the same way');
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

// ---------------------------------------------------------------------------
// The French literals asserted below are the interface strings themselves: the
// HTTP client of lib.php requests Accept-Language: fr, so that the labels these
// tests expect do not depend on the server's fallback.
group('Session and authentication');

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
    $start = microtime(true);
    $res = $anon->attemptLogin($user, $pass);
    $elapsed = microtime(true) - $start;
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

// ---------------------------------------------------------------------------
group('The server cannot read the secrets');

test('the payload is stored as-is, with no decryption possible', function () use ($http, $token) {
    $marker = 'PLAINTEXTTHATMUSTNEVERAPPEAR';
    $payload = ['v' => 1, 'iv' => 'AAAA', 'salt' => 'BBBB', 'iter' => 310000, 'pwd' => 0,
                'ct' => base64_encode($marker)];
    $id = $http->createSecret(['payload' => $payload], $token)->json()['id'];

    $stored = db()->query('SELECT payload FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    // The server keeps the JSON container unchanged: it decodes nothing,
    // derives no key, and has no way of obtaining the plaintext.
    assert_eq($payload, json_decode((string) $stored, true), 'payload kept without transformation');
    assert_not_contains($marker, (string) $stored, 'no server-side decryption');
});

test('no column keeps a key or a password', function () {
    $cols = table_columns(db(), 'pastes');
    foreach (['key', 'urlkey', 'password', 'passphrase', 'plaintext'] as $forbidden) {
        assert_true(!in_array($forbidden, $cols, true), "\"$forbidden\" column absent from the schema");
    }
});

test('the deletion token is stored hashed, never in the clear', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    $stored = db()->query('SELECT delete_hash FROM pastes WHERE id = ' . db()->quote($d['id']))->fetchColumn();
    assert_true($stored !== $d['delete_token'], 'the raw token is not in the database');
    assert_eq(hash('sha256', $d['delete_token']), $stored, 'SHA-256 digest recorded');
});

test('account passwords are hashed with a recognised algorithm', function () {
    $hash = (string) db()->query('SELECT pass_hash FROM users LIMIT 1')->fetchColumn();
    assert_matches('/^\$(2y|argon2i?d?)\$/', $hash, 'bcrypt or argon2, never plaintext or MD5');
    $info = password_get_info($hash);
    assert_true($info['algo'] !== null && $info['algo'] !== '0', 'algorithm recognised by PHP');
});

// ---------------------------------------------------------------------------
group('The inventory belongs to its owner alone');

// A second account, to make sure that the list is partitioned rather than
// merely filtered on screen.
$intruderName = 'intrus-inventaire';
$intruderPass = 'motdepasseintrus';
db()->prepare('DELETE FROM users WHERE username = ?')->execute([$intruderName]);
db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
    ->execute([$intruderName, password_hash($intruderPass, PASSWORD_DEFAULT), time()]);

$intruder = new Http($base);
$intruder->login($intruderName, $intruderPass);

test('the inventory demands a session', function () use ($base) {
    $anon = new Http($base);
    $res = $anon->get('/secrets.php');
    assert_eq(302, $res->status, 'anonymous visitor turned away');
    assert_contains('login.php', (string) $res->header('Location'), 'sent to sign in');
});

test('a signed-in user sees their own secrets and nobody else\'s', function () use ($http, $token, $intruder) {
    // The identifier is all an entry carries, so it is what the partitioning
    // has to keep out of a stranger's page.
    $mine = $http->createSecret([], $token)->json()['id'];

    assert_contains($mine, $http->get('/secrets.php')->body, 'the owner finds their secret');
    assert_not_contains($mine, $intruder->get('/secrets.php')->body, 'somebody else does not');
});

test('a signed-in user cannot delete a secret that is not theirs', function () use ($http, $token, $intruder) {
    // Deleting from the list is the owner's right; the deletion token is the
    // token holder's. Holding neither grants nothing.
    $id = $http->createSecret([], $token)->json()['id'];

    $page = $intruder->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $intruder->post('/secrets.php', ['csrf' => $m[1] ?? '', 'id' => $id, 'action' => 'delete']);

    assert_eq(200, $http->get('/api.php?id=' . $id)->status, 'the secret is still readable');
    $gone = db()->query('SELECT gone FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(null, $gone, 'and still considered live');
});

test('a signed-in user cannot erase somebody else\'s history', function () use ($http, $token, $intruder) {
    $id = $http->createSecret([], $token)->json()['id'];
    db()->prepare("UPDATE pastes SET gone = ?, gone_cause = 'deleted' WHERE id = ?")->execute([time(), $id]);

    $page = $intruder->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $intruder->post('/secrets.php', ['csrf' => $m[1] ?? '', 'id' => $id, 'action' => 'forget']);

    $left = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(1, (int) $left, 'the entry stays in its owner\'s history');
});

test('clearing the history spares live secrets', function () use ($http, $token) {
    // The sweep takes away entries, never ciphertext: a secret still readable
    // has no business disappearing from the list that watches it.
    $alive = $http->createSecret(['expire' => 'never'], $token)->json()['id'];
    $spent = $http->createSecret(['burn' => true], $token)->json()['id'];
    $http->get('/api.php?id=' . $spent);

    $page = $http->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $http->post('/secrets.php', ['csrf' => $m[1] ?? '', 'action' => 'clear']);

    assert_eq(200, $http->get('/api.php?id=' . $alive)->status, 'the live secret is untouched');
    $left = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($alive))->fetchColumn();
    assert_eq(1, (int) $left, 'and still listed');
    $swept = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($spent))->fetchColumn();
    assert_eq(0, (int) $swept, 'the finished one is gone');
});

test('clearing one history leaves everybody else\'s alone', function () use ($http, $token, $intruder) {
    $mine = $http->createSecret([], $token)->json()['id'];
    db()->prepare("UPDATE pastes SET gone = ?, gone_cause = 'expired' WHERE id = ?")->execute([time(), $mine]);

    $page = $intruder->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $intruder->post('/secrets.php', ['csrf' => $m[1] ?? '', 'action' => 'clear']);

    $left = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($mine))->fetchColumn();
    assert_eq(1, (int) $left, 'a stranger sweeping their own history clears none of mine');
});

test('the inventory never puts a ciphertext on the page', function () use ($http, $token) {
    // The list needs dates, states and one flag; the payload it has no use for.
    // Selecting it "just in case" would read hundreds of ciphertexts into
    // memory and put them one HTML mistake away from being displayed.
    $marker = 'Q0lQSEVSVEVYVEVOQ0xBSVI';
    $http->createSecret(['payload' => ['v' => 1, 'iv' => 'AAAA', 'salt' => 'BBBB', 'iter' => 310000,
                                       'pwd' => 1, 'ct' => $marker]], $token);
    $page = $http->get('/secrets.php')->body;
    assert_not_contains($marker, $page, 'no ciphertext reaches the page');
    assert_contains('Mot de passe', $page, 'though the flag it carries is read');
});

test('the password badge is read whether the flag is a number or a boolean', function () use ($http, $token) {
    // The payload is opaque to the server: it stores what the caller sent and
    // gives it back unchanged. The browser writes 1 or 0, another client may
    // well write true — the bench's own smoke journey does — and the flag is
    // lifted out in SQL, where every engine reads a JSON boolean its own way.
    // MySQL returns the text "true" where SQLite returns 1: read literally,
    // the badge silently disappears for whoever wrote a boolean.
    // Counted rather than looked for: the inventory already holds secrets from
    // the tests above, so only one more badge than a moment ago proves that
    // this secret earned its own.
    $badges = static fn (): int => substr_count($http->get('/secrets.php')->body, '>Mot de passe<');
    foreach ([true, 1] as $flag) {
        $before = $badges();
        $http->createSecret(['payload' => ['v' => 1, 'iv' => 'AAAA', 'salt' => 'BBBB', 'iter' => 310000,
                                           'pwd' => $flag, 'ct' => 'Q0lQSEVS']], $token);
        assert_eq($before + 1, $badges(), 'badge shown for pwd = ' . var_export($flag, true));
    }
});

test('the inventory refuses a write without a CSRF token', function () use ($http, $token) {
    // The session cookie is SameSite=Lax, so another site can drive a POST at
    // top level: the token is what stops it.
    $id = $http->createSecret([], $token)->json()['id'];
    $http->post('/secrets.php', ['id' => $id, 'action' => 'delete']);
    $gone = db()->query('SELECT gone FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(null, $gone, 'nothing deleted without the token');
});

test('the access log records the address the server saw, not the one claimed', function () use ($http, $token) {
    // X-Forwarded-For is written by whoever sends the request: trusting it
    // would let a reader dictate what the log says about them.
    $id = $http->createSecret([], $token)->json()['id'];
    $http->request('GET', '/api.php?id=' . $id, null, ['X-Forwarded-For' => '203.0.113.66']);
    $ip = db()->query('SELECT ip FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn();
    assert_true($ip !== '203.0.113.66', 'the claimed address is not what gets recorded');
});

// ---------------------------------------------------------------------------
group('An inventory longer than a page');

// An account of its own, seeded directly: the entries the other tests left
// behind would make every count below a guess.
$librarianName = 'inventaire-long';
db()->prepare('DELETE FROM users WHERE username = ?')->execute([$librarianName]);
db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
    ->execute([$librarianName, password_hash('motdepasselong', PASSWORD_DEFAULT), time()]);
$librarianId = (int) db()->lastInsertId();
$perPage = config()['secrets_per_page'];
$insert = db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, owner_id) VALUES (?, ?, 0, ?, ?, ?)');
// All in the same second: insertion order alone has to tell them apart.
for ($i = 1; $i <= $perPage + 2; $i++) {
    $insert->execute([sprintf('longlist%04d', $i), '{}', 'h', 1_700_000_000, $librarianId]);
}
$librarian = new Http($base);
$librarian->login($librarianName, 'motdepasselong');
$listed = static function (string $path) use ($librarian): array {
    preg_match_all('/<h2 class="ident">([^<]+)</', $librarian->get($path)->body, $m);
    return $m[1];
};

test('every entry appears on exactly one page, newest first', function () use ($listed, $perPage) {
    $first = $listed('/secrets.php');
    $second = $listed('/secrets.php?page=2');
    assert_eq($perPage, count($first), 'a full first page');
    assert_eq(['longlist0002', 'longlist0001'], $second, 'the oldest two on the second');
    assert_eq(sprintf('longlist%04d', $perPage + 2), $first[0], 'the newest heads the list');
    assert_eq([], array_intersect($first, $second), 'nothing shown twice');
});

test('a page number that makes no sense still shows entries', function () use ($listed, $perPage) {
    assert_eq(2, count($listed('/secrets.php?page=99')), 'past the end: the last page');
    foreach (['0', '-3', 'abc', '1e9999', ''] as $page) {
        assert_true(count($listed('/secrets.php?page=' . $page)) > 0, "\"$page\" shows a page");
    }
    assert_eq($perPage, count($listed('/secrets.php?page[]=2')), 'an array is no page number');
});

test('reads and accesses are attributed to the right entry', function () use ($librarian) {
    // Recent dates: the readers of old accesses are forgotten.
    $log = db()->prepare("INSERT INTO paste_reads (paste_id, at, outcome, ip, agent) VALUES (?, ?, ?, '192.0.2.1', ?)");
    $log->execute(['longlist0001', time() - 90, 'served', 'Agent-One']);
    $log->execute(['longlist0002', time() - 80, 'served', 'Agent-Two-A']);
    $log->execute(['longlist0002', time() - 70, 'served', 'Agent-Two-B']);
    $log->execute(['longlist0002', time() - 60, 'gone', 'Agent-Two-C']);

    [, $two, $one] = explode('<article', $librarian->get('/secrets.php?page=2')->body);
    assert_contains('Consulté une fois', $one, 'one read');
    assert_contains('Agent-One', $one, 'its reader');
    assert_not_contains('Agent-Two', $one, 'and nobody else\'s');
    assert_contains('Consulté 2 fois', $two, 'a replayed link is not a read');
    assert_true(strpos($two, 'Agent-Two-C') < strpos($two, 'Agent-Two-A'), 'latest access first');
});

test('a log flooded before it was capped is cut on display, for that entry alone', function () use ($librarian) {
    $max = config()['access_log_max'];
    db()->beginTransaction();
    $log = db()->prepare("INSERT INTO paste_reads (paste_id, at, outcome, agent) VALUES ('longlist0002', ?, 'gone', 'Flood')");
    for ($i = 0; $i < $max + 20; $i++) {
        $log->execute([time() + $i]);
    }
    db()->commit();
    $page = $librarian->get('/secrets.php?page=2')->body;
    assert_eq($max, substr_count($page, '>Flood<'), 'no more rows than the cap');
    assert_contains('Agent-One', $page, 'the other entry keeps its own');
});

test('acting on an entry comes back to the page it was on', function () use ($librarian) {
    $page = $librarian->get('/secrets.php?page=2')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    assert_contains('action="secrets.php?page=2"', $page, 'the form knows its page');
    $res = $librarian->post('/secrets.php?page=2', ['csrf' => $m[1], 'id' => 'longlist0001', 'action' => 'delete']);
    assert_contains('page=2', (string) $res->header('Location'), 'sent back there');
    assert_contains('(1 terminés)', $librarian->get('/secrets.php')->body, 'and the sweep counts it from any page');
});

db()->prepare('DELETE FROM pastes WHERE owner_id = ?')->execute([$librarianId]);
db()->prepare('DELETE FROM users WHERE id = ?')->execute([$librarianId]);

// ---------------------------------------------------------------------------
group('Injection');

test('an identifier containing SQL does not disturb the query', function () use ($http) {
    // The format filter rejects before the prepared statement is even reached:
    // two barriers.
    $res = $http->get('/api.php?id=' . urlencode("' OR 1=1 --"));
    assert_eq(400, $res->status, 'injection attempt rejected');
    assert_true((int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn() >= 0, 'table intact');
});

test('a username containing SQL does not disturb sign-in', function () use ($base) {
    $anon = new Http($base);
    preg_match('/name="csrf" value="([^"]+)"/', $anon->get('/login.php')->body, $m);
    $res = $anon->post('/login.php', [
        'csrf' => $m[1], 'username' => "' OR '1'='1", 'password' => 'x',
    ]);
    assert_contains('Identifiants incorrects', $res->body, 'no session opened by injection');
    assert_true((int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0, 'users table intact');
});

test('the username is escaped when displayed', function () use ($base) {
    // An account with a booby-trapped name must not inject script into index.php.
    $name = '<img src=x onerror=alert(1)>';
    $hash = password_hash('testpassword', PASSWORD_DEFAULT);
    // Removed then inserted rather than replaced in one go: "INSERT OR REPLACE"
    // is SQLite's own spelling, and this suite runs against whichever engine
    // the instance was started with.
    db()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?,?,?)')
        ->execute([$name, $hash, time()]);

    $c = new Http($base);
    $c->login($name, 'testpassword');
    $page = $c->get('/index.php')->body;
    assert_not_contains('<img src=x', $page, 'tag not interpreted');
    assert_contains('&lt;img src=x', $page, 'displayed escaped');

    db()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
});

test('fields sent as arrays never crash a page', function () use ($http, $base) {
    preg_match('/name="csrf" value="([^"]+)"/', $http->get('/secrets.php')->body, $m);
    $csrf = $m[1];
    $anon = new Http($base);
    preg_match('/name="csrf" value="([^"]+)"/', $anon->get('/login.php')->body, $m);
    $anonCsrf = $m[1];
    foreach ([
        'sign-in, token'       => $anon->post('/login.php', 'csrf[]=x'),
        'sign-in, credentials' => $anon->post('/login.php', "csrf=$anonCsrf&username[]=x&password[]=y"),
        'sign-in, bad UTF-8'   => $anon->post('/login.php', "csrf=$anonCsrf&username=%ff%fe&password=%00x"),
        'sign-out'             => $http->post('/logout.php', 'csrf[]=x'),
        'deletion, fields'     => $http->post('/delete.php', "csrf=$csrf&id[]=x&token[]=y"),
        'inventory, token'     => $http->post('/secrets.php', 'csrf[]=x'),
        'inventory, fields'    => $http->post('/secrets.php', "csrf=$csrf&action[]=delete&id[]=x"),
        'inventory, notice'    => $http->get('/secrets.php?done[]=x&n[]=y'),
        'language'             => $http->get('/index.php?lang[]=fr'),
    ] as $what => $res) {
        assert_true($res->status < 500, "$what: HTTP {$res->status}");
        assert_not_contains('internal_error', $res->body, "$what: no error in the page either");
    }
    db()->exec('DELETE FROM login_attempts');
});

// ---------------------------------------------------------------------------
group('Choosing the language opens nothing');

test('a "lang" parameter that is a path loads no file', function () use ($http) {
    foreach (['../config', '/etc/passwd', 'fr/../../config', '../../../../etc/passwd'] as $lang) {
        $res = $http->get('/index.php?lang=' . rawurlencode($lang));
        assert_eq(200, $res->status, "\"$lang\" does not break the page");
        assert_not_contains('STASHBIN_DB', $res->body, "\"$lang\" does not leak the configuration");
        assert_contains('lang="fr"', $res->body, "\"$lang\" does not override the requested language");
    }
});

test('a language we cannot serve yields English, never an empty dictionary', function () use ($base) {
    // The fallback must be a real language: served empty, the interface would
    // show its key identifiers on screen.
    // login.php rather than index.php: the client has no session, and a
    // redirect would return no body to inspect.
    $silent = new Http($base, language: null);
    foreach ([null, 'de, es', 'xx-yy'] as $header) {
        $res = $silent->request('GET', '/login.php', null, $header === null ? [] : ['Accept-Language' => $header]);
        assert_contains('lang="en"', $res->body, 'English served for want of better');
        assert_contains('Sign in', $res->body, 'labels really translated');
        assert_not_contains('login.submit', $res->body, 'no raw key displayed');
        assert_not_contains('login.intro', $res->body, 'no raw key displayed');
    }
});

test('a booby-trapped "lang" parameter is not echoed raw into the page', function () use ($http) {
    // The value comes back in the "lang" attribute and in the links the page
    // builds: it must arrive there escaped, or not at all.
    $res = $http->get('/index.php?lang=' . rawurlencode('"><script>alert(1)</script>'));
    assert_not_contains('<script>alert(1)', $res->body, 'no script injected');
});

test('a hostile Accept-Language header does not disturb the page', function () use ($http) {
    foreach (['<script>alert(1)</script>', '../../etc/passwd', str_repeat('fr,', 500) . 'fr'] as $header) {
        $res = $http->request('GET', '/index.php', null, ['Accept-Language' => $header]);
        assert_eq(200, $res->status, 'page served despite an aberrant header');
        assert_not_contains('<script>alert(1)', $res->body, 'no script injected');
    }
});

test('the pages announce that their content depends on the language', function () use ($http) {
    // Without "Vary", an intermediate cache would serve everyone the first
    // visitor's language — including on the sign-in page.
    foreach (['/index.php', '/view.php?id=nonexistent', '/api.php?id=' . str_repeat('z', 16)] as $path) {
        $res = $http->get($path);
        assert_contains('Accept-Language', (string) $res->header('Vary'), "\"$path\" sets the Vary header");
    }
});

test('the language changes neither the encryption nor what the server keeps', function () use ($http, $token) {
    // Translation is presentation: it must touch nothing the product promises.
    $payload = ['v' => 1, 'iv' => 'SVYxMjM', 'salt' => 'U0VMMTIz', 'iter' => 310000, 'pwd' => 0, 'ct' => 'Q0lQSEVS'];
    $id = $http->createSecret(['payload' => $payload], $token)->json()['id'];
    $got = $http->request('GET', '/api.php?id=' . $id . '&lang=en', null, ['Accept-Language' => 'en'])->json();
    assert_eq($payload, $got['payload'], 'payload returned unchanged in English');

    $stored = db()->query('SELECT payload FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq($payload, json_decode((string) $stored, true), 'database unchanged');
});

exit(summary('Security regressions'));
