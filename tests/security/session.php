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
    $file = static fn (string $id): string => (session_save_path() ?: sys_get_temp_dir()) . "/sess_$id";
    assert_eq([false, true], [file_exists($file($m1[1])), file_exists($file($m2[1]))], 'and nothing is left of the first session');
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

test('the button of an older page says that one is still signed in, and offers another', function () use ($base, $user, $pass) {
    $c = new Http($base);
    $c->login($user, $pass);
    $res = $c->post('/logout.php', ['csrf' => str_repeat('0', 64)]);
    assert_contains("toujours connecté sur ce navigateur", $res->body, 'not in silence');
    preg_match_all('/name="csrf" value="([^"]+)"/', $res->body, $m);
    $c->post('/logout.php', ['csrf' => end($m[1])]);
    assert_eq(302, $c->get('/index.php')->status, 'and that one works');
});

test('a form sent by another site never takes the place of a session', function () use ($base) {
    $ours = static fn (Response $res): array => preg_grep('/^(__Host-)?stashbin=/', $res->headerAll('Set-Cookie'));
    foreach (['/login.php', '/logout.php', '/api.php', '/delete.php', '/invite.php', '/index.php'] as $page) {
        foreach ([['Sec-Fetch-Site' => 'cross-site'], ['Sec-Fetch-Site' => 'same-site'], ['Origin' => 'https://evil.example']] as $from) {
            // Without cookies: SameSite keeps them out.
            $res = (new Http($base))->post($page, ['x' => '1'], $from);
            assert_eq([], $ours($res), $page . ' ' . json_encode($from));
        }
    }
    assert_eq(1, count($ours((new Http($base))->post('/login.php', ['x' => '1'], ['Sec-Fetch-Site' => 'same-origin']))), 'a page of ours gets one');
});

test('over HTTPS, a neighbouring site cannot plant a session here', function () use ($user, $pass) {
    with_instance(['STASHBIN_TRUST_PROXY' => '1'], static function (string $at) use ($user, $pass): void {
        $over = ['X-Forwarded-Proto' => 'https'];
        $c = new Http($at);
        preg_match('/name="csrf" value="([^"]+)"/', $c->request('GET', '/login.php', null, $over)->body, $m);
        $res = $c->post('/login.php', ['csrf' => $m[1], 'username' => $user, 'password' => $pass, 'remember' => '1'], $over);
        assert_eq(302, $res->status, 'signed in');
        $set = implode("\n", $res->headerAll('Set-Cookie'));
        // What makes a browser refuse one that comes from elsewhere.
        assert_matches('/^__Host-stashbin=[^;]+; path=\/; secure/mi', $set, 'the session');
        assert_matches('/^__Host-stashbin_remember=[^;]+;.*path=\/; secure/mi', $set, 'staying signed in');
        assert_not_contains('domain=', strtolower($set), 'for this name alone');
        preg_match('/__Host-stashbin=([^;]+)/', $set, $m);
        assert_eq(302, (new Http($at))->request('GET', '/index.php', null, $over + ['Cookie' => "stashbin=$m[1]"])->status, 'under its plain name it is worth nothing');
        db()->exec('DELETE FROM remembered_logins');
    });
    db()->exec("DELETE FROM milestones WHERE name = 'https'");
});

test('a session ends by itself, unused for two hours or a day old', function () use ($base, $user, $pass) {
    $age = static function (string $field, int $seconds) use ($base, $user, $pass): int {
        $c = new Http($base);
        $c->login($user, $pass);
        $cookie = implode("\n", $c->cookies());
        assert_eq(1, preg_match('/^stashbin=(\S+)/m', $cookie, $m), $cookie);
        $file = (session_save_path() ?: sys_get_temp_dir()) . "/sess_$m[1]";
        $kept = (string) file_get_contents($file);
        $older = preg_replace_callback("/$field\|i:(\d+);/", static fn (array $n): string => "$field|i:" . ($n[1] - $seconds) . ';', $kept, -1, $found);
        assert_eq(1, $found, "$field in $kept");
        file_put_contents($file, $older);
        return $c->get('/index.php')->status;
    };
    assert_eq([200, 302], [$age('seen', SESSION_IDLE - 60), $age('seen', SESSION_IDLE + 60)], 'without a visit');
    assert_eq([200, 302], [$age('since', SESSION_LONGEST - 60), $age('since', SESSION_LONGEST + 60)], 'whatever the visits');
});

test('a browser that keeps no cookie is told so, and one with a damaged cookie gets another', function () use ($base, $user, $pass) {
    $res = (new Http($base))->post('/login.php', ['csrf' => 'x', 'username' => $user, 'password' => $pass]);
    assert_contains('Autorisez les cookies', $res->body, 'not "session expired" for ever');
    $res = (new Http($base))->request('GET', '/login.php', null, ['Cookie' => 'stashbin=!!!']);
    assert_matches('/^stashbin=[A-Za-z0-9,-]{22,}/', implode("\n", $res->headerAll('Set-Cookie')), 'a sound one');
    assert_not_contains('Warning', $res->body, 'and no error shown');
});

test('signing in leads to the page that asked for it, if it is one of ours', function () use ($base, $user, $pass) {
    foreach (['secrets' => 'secrets', 'users' => 'users', 'index' => 'index'] as $wanted => $reached) {
        $c = new Http($base);
        $c->get("/$wanted.php");
        $res = $c->attemptLogin($user, $pass);
        assert_matches("~^$reached\.php~", (string) $res->header('Location'), $wanted);
    }
    assert_matches('~^index\.php~', (string) (new Http($base))->attemptLogin($user, $pass)->header('Location'), 'nothing asked for');
});

test('the sign-in page says what to do about a forgotten password, and leaves the name as typed', function () use ($base) {
    $page = (new Http($base))->get('/login.php')->body;
    assert_contains('Mot de passe oublié', $page, 'whom to ask');
    assert_matches('/name="username"[^>]*autocapitalize="none" spellcheck="false"/', $page, 'a phone adds no capital');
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

// As if this many sign-ins had failed from here, on names of all kinds.
$failed = static function (int $times): void {
    $seed = db()->prepare('INSERT INTO login_attempts (bucket, at) VALUES (?, ?)');
    for ($i = 0; $i < $times; $i++) {
        $seed->execute([array_keys(login_buckets('', '127.0.0.1'))[0], time()]);
    }
};

test('ten failures on one account close it for that address, and for nobody else in the building', function () use ($base, $user, $pass, $forgive) {
    $forgive();
    $id = create_account('sec-clumsy', password_hash('a long password', PASSWORD_DEFAULT));
    $anon = new Http($base);
    // Twice as many: a script left with an old password insists.
    for ($i = 1; $i <= 2 * config()['login_max_failures']; $i++) {
        assert_eq($i > config()['login_max_failures'] ? 429 : 200, $anon->attemptLogin('sec-clumsy', 'wrong')->status, "failure $i");
    }
    assert_eq(429, $anon->attemptLogin('sec-clumsy', 'a long password')->status, 'even with the right password');
    assert_eq(302, $anon->attemptLogin($user, $pass)->status, 'their neighbour comes in');

    // The ordinary remedy for a forgotten password.
    assert_eq('accepted', accept_invitation(issue_invitation($id), 'a newer password'), 'a new password, by a link');
    assert_eq(302, (new Http($base))->attemptLogin('sec-clumsy', 'a newer password')->status, 'opens the account at once');
    delete_account($id);
    $forgive();
});

test('refusals and locks are in the log, without the names that belong to nobody', function () use ($user, $forgive) {
    $forgive();
    $log = (string) tempnam(sys_get_temp_dir(), 'log');
    $before = ini_set('error_log', $log);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.7';
    for ($i = 0; $i < config()['login_max_failures'] + 3; $i++) {
        sign_in($user, 'wrong');
    }
    sign_in('my-password-by-mistake', 'x');
    unset($_SERVER['REMOTE_ADDR']);
    ini_set('error_log', (string) $before);
    $said = (string) file_get_contents($log);
    unlink($log);
    $forgive();
    assert_eq(config()['login_max_failures'], substr_count($said, "sign-in refused for \"$user\" from 192.0.2.7"), $said);
    assert_eq(1, substr_count($said, 'too many failed sign-ins'), 'once, however much they insist');
    assert_contains('a name unknown here', $said, 'somebody else');
    assert_not_contains('my-password-by-mistake', $said, 'who may have typed a password there');
});

test('an address that keeps failing is turned away, even with the right password', function () use ($base, $user, $pass, $forgive, $failed) {
    $forgive();
    $anon = new Http($base);
    $failed(config()['login_max_failures_address'] - 2);
    for ($i = 0; $i < 2; $i++) {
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
    $page = (new Http($base))->attemptLogin('somebody-else', 'wrong')->body;
    assert_contains('value="somebody-else"', $page, 'the name does not have to be typed again');
    assert_matches('/name="password"[^>]*autofocus/', $page, 'and the keyboard is where the mistake was');
    assert_not_contains('value="wrong"', $page, 'the password does');
    $before = (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    assert_eq(302, (new Http($base))->attemptLogin($user, $pass)->status, 'signed in');
    assert_eq($before, (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(), 'the count did not move');
    $forgive();
});

test('simultaneous guesses do not slip past the limit together', function () use ($base, $user, $pass, $forgive, $failed) {
    $forgive();
    $max = config()['login_max_failures'];
    $failed(config()['login_max_failures_address'] - $max);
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

// Signed in with the box ticked, on an account made for the test.
$stay = static function (string $name, string $password = 'a long password') use ($base): Http {
    $browser = new Http($base);
    assert_eq(302, $browser->submit('/login.php', ['username' => $name, 'password' => $password, 'remember' => '1'])->status, 'signed in');
    return $browser;
};
$open = static fn (Http $browser): bool => $browser->get('/index.php')->status === 200;

test('staying signed in is asked for, and only its digest is stored', function () use ($base, $user, $pass) {
    $plain = new Http($base);
    $res = $plain->attemptLogin($user, $pass);
    assert_not_contains('stashbin_remember', implode(' ', $res->headerAll('Set-Cookie')), 'nothing by default');
    assert_eq(302, $plain->withoutSession()->get('/index.php')->status, 'and the session is all there is');

    $res = (new Http($base))->submit('/login.php', ['username' => $user, 'password' => $pass, 'remember' => '1']);
    $cookie = implode("\n", preg_grep('/^stashbin_remember=/', $res->headerAll('Set-Cookie')));
    assert_matches('/^stashbin_remember=([\w-]{43});/', $cookie, 'a cookie of its own');
    assert_contains('HttpOnly', $cookie, 'unreachable from JavaScript');
    assert_contains('SameSite=Lax', $cookie, 'protected against cross-site requests');
    // PHP works it out from a date: a second less when the clock ticks in between.
    assert_matches('/Max-Age=(2592000|2591999);/', $cookie, 'and an end, thirty days away');
    preg_match('/=([\w-]+)/', $cookie, $m);
    $stored = json_encode(db()->query('SELECT * FROM remembered_logins')->fetchAll());
    assert_not_contains($m[1], $stored, 'the token is not in the database');
    assert_contains(hash('sha256', $m[1]), $stored, 'its digest is');
});

test('a browser that stays signed in outlives its session, and so does the form it left open', function () use ($stay, $open, $user, $pass) {
    $browser = $stay($user, $pass);
    $csrf = $browser->csrfToken();
    $later = $browser->withoutSession();
    assert_eq(201, $later->createSecret([], $csrf)->status, 'the secret being written is accepted');
    assert_true($open($later), 'and the pages open');
    $again = $browser->withoutSession();
    assert_eq(403, $again->createSecret([], str_repeat('0', 64))->status, 'the CSRF token is still required');
});

test('signing out ends it, even for a copy of the cookie', function () use ($stay, $open, $user, $pass) {
    $browser = $stay($user, $pass);
    $other = $stay($user, $pass);
    $csrf = $browser->csrfToken();
    $copy = $browser->withoutSession();
    // From a page left open longer than its session lasted.
    $late = $browser->withoutSession();
    $late->post('/logout.php', ['csrf' => $csrf]);
    assert_true(!$open($late), 'signed out');
    assert_true(!$open($copy), 'the copy opens nothing');
    assert_true($open($other->withoutSession()), 'another browser stays signed in');
});

test('whatever ends the sessions of an account ends this too', function () use ($account, $stay, $open) {
    [$id] = $account('sec-remember');
    $changes = [
        'password changed' => static fn () => set_password($id, 'a long password'),
        'closed, then opened again' => static function () use ($id): void {
            change_account($id, 'disable');
            change_account($id, 'enable');
        },
        'expired' => static fn () => db()->prepare('UPDATE remembered_logins SET expires = ? WHERE user_id = ?')
            ->execute([time() - 1, $id]),
    ];
    foreach ($changes as $what => $change) {
        $browser = $stay('sec-remember');
        assert_true($open($browser->withoutSession()), "before: $what");
        $change();
        assert_true(!$open($browser->withoutSession()), $what);
    }
    $count = static fn (): int => (int) db()->query("SELECT COUNT(*) FROM remembered_logins WHERE user_id = $id")->fetchColumn();
    $stay('sec-remember');
    db()->exec("UPDATE remembered_logins SET expires = 1 WHERE user_id = $id");
    run_purge('web');
    assert_eq(0, $count(), 'what has expired is purged');
    $browser = $stay('sec-remember');
    delete_account($id);
    assert_eq(0, $count(), 'and nothing is left of a deleted account');
    assert_true(!$open($browser->withoutSession()), 'which opens nothing');
});

test('changing one\'s password keeps this browser signed in, and no other', function () use ($account, $stay, $open) {
    [$id] = $account('sec-remember-change');
    $mine = $stay('sec-remember-change');
    $other = $stay('sec-remember-change');
    $mine->submit('/account.php', ['current' => 'a long password', 'new' => 'another password', 'again' => 'another password']);
    assert_true($open($mine->withoutSession()), 'this one');
    assert_true(!$open($other->withoutSession()), 'not the other');
    delete_account($id);
});

test('signing in again without asking to stay signed in means just that', function () use ($account, $stay, $open) {
    [$id] = $account('sec-unticked');
    $browser = $stay('sec-unticked');
    // Changed elsewhere: this browser is put out, its cookie stays behind.
    set_password($id, 'second password');
    $browser->submit('/login.php', ['username' => 'sec-unticked', 'password' => 'second password']);
    $browser->submit('/account.php', ['current' => 'second password', 'new' => 'third password', 'again' => 'third password']);
    assert_true($open($browser), 'signed in');
    assert_true(!$open($browser->withoutSession()), 'for this session only');
    delete_account($id);
});

test('what was about to be shown to somebody is not shown to the next one on the same browser', function () use ($base, $account) {
    [$first] = $account('sec-first');
    [$second] = $account('sec-second');
    $browser = new Http($base);
    $browser->login('sec-first', 'a long password');
    $browser->submit('/tokens.php', ['action' => 'create', 'name' => 'unseen', 'expires' => '']);
    set_password($first, 'changed elsewhere');
    $browser->login('sec-second', 'a long password');
    $page = $browser->get('/tokens.php')->body;
    assert_contains('Aucun token.', $page, 'their own page');
    assert_not_contains('stash_', $page, 'without the token of the other');
    delete_account($first);
    delete_account($second);
});

test('the installed version is shown to people signed in, not to strangers', function () use ($http, $base) {
    $release = '/releases/tag/' . STASHBIN_VERSION;
    assert_contains($release, $http->get('/about.php')->body, 'signed in');
    assert_not_contains(STASHBIN_VERSION, (new Http($base))->get('/about.php')->body, 'a stranger');
});

test('a page left open too long can be sent again', function () use ($http, $token, $base, $account) {
    [$id] = $account('sec-slow');
    $link = issue_invitation($id);
    $guest = new Http($base);
    $guest->get('/login.php');
    $sent = $guest->post('/invite.php', ['csrf' => 'stale', 'token' => $link, 'new' => 'a new password', 'again' => 'a new password']);
    assert_eq(403, $sent->status, 'refused at first');
    assert_contains('name="token" value="' . $link . '"', $sent->body, 'the invitation is still in the form');

    $secret = $http->createSecret([], $token)->json();
    $sent = $http->post('/delete.php', ['csrf' => 'stale', 'id' => $secret['id'], 'token' => $secret['delete_token']]);
    assert_eq(403, $sent->status, 'the deletion as well');
    preg_match('/name="csrf" value="([^"]+)".*name="token" value="([^"]+)"/s', $sent->body, $m);
    assert_eq(200, $http->post('/delete.php', ['csrf' => $m[1], 'id' => $secret['id'], 'token' => $m[2]])->status, 'and works from there');
    delete_account($id);
});
