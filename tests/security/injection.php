<?php
// Hostile input, and what a language choice could open.
declare(strict_types=1);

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
        'deletion, bad UTF-8'  => $http->post('/delete.php', "csrf=$csrf&id=%ff%fe&token=y"),
        'inventory, bad UTF-8' => $http->post('/secrets.php', "csrf=$csrf&action=delete&id=%ff%fe"),
        'history, bad UTF-8'   => $http->post('/secrets.php', "csrf=$csrf&action=forget&id=%ff%fe"),
        'accounts, huge number' => $http->post('/users.php', "csrf=$csrf&action=disable&id=99999999999999999999"),
        'tokens, huge number'  => $http->post('/tokens.php', "csrf=$csrf&action=revoke&id=99999999999999999999"),
        'inventory, notice'    => $http->get('/secrets.php?done[]=x&n[]=y'),
        'language'             => $http->get('/index.php?lang[]=fr'),
    ] as $what => $res) {
        assert_true($res->status < 500, "$what: HTTP {$res->status}");
        assert_not_contains('internal_error', $res->body, "$what: no error in the page either");
    }
    db()->exec('DELETE FROM login_attempts');
});

test('a name cut short by a null byte is not the account it starts with', function () use ($base, $user, $pass) {
    // Read as that account, it would be counted as another one: guessing would
    // go on past the number of failures an account may accumulate.
    // Through the form: Apache itself cuts the name of an HTTP Basic header.
    $anon = new Http($base);
    preg_match('/name="csrf" value="([^"]+)"/', $anon->get('/login.php')->body, $m);
    $anon->post('/login.php', "csrf=$m[1]&username=" . rawurlencode("$user\0x") . '&password=' . rawurlencode($pass));
    assert_eq(302, $anon->get('/secrets.php')->status, 'not signed in, even with the right password');
    db()->exec('DELETE FROM login_attempts');
});

test('an account name is escaped wherever the administration shows it', function () use ($http) {
    $name = '<img src=x onerror=alert(1)>"';
    $http->submit('/invitations.php', ['action' => 'create', 'username' => $name]);
    $page = $http->get('/invitations.php')->body . $http->get('/users.php')->body;
    assert_not_contains('<img src=x', $page, 'neutralised');
    assert_contains(e($name), $page, 'shown as text');
    db()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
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
    foreach ([null, 'tlh, xx', 'xx-yy'] as $header) {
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
