<?php
// Links that let somebody choose a password, and changing one's own.
declare(strict_types=1);

group('Invitations');

test('an invitation is kept hashed and shown only once', function () use ($http, $user_row, $invitation) {
    $res = $http->submit('/invitations.php', ['action' => 'create', 'username' => 'sec-invited']);
    assert_not_contains('#', (string) $res->header('Location'), 'not in the redirect');
    $token = $invitation($http);
    assert_eq(32, strlen($token), 'link shown');
    assert_eq('', $invitation($http), 'not on the next visit');
    $id = (int) db()->query("SELECT id FROM users WHERE username = 'sec-invited'")->fetchColumn();
    assert_eq(hash('sha256', $token), $user_row($id)['invite_hash'], 'digest only');
    delete_account($id);
});

test('an account awaiting its invitation cannot be signed in to', function () use ($base) {
    $id = create_account('sec-waiting');
    foreach (['', 'anything at all'] as $password) {
        assert_eq(null, verify_credentials('sec-waiting', $password), json_encode($password));
    }
    delete_account($id);
});

test('an invitation works once, and only the latest one', function () use ($base) {
    $id = create_account('sec-once');
    $first = issue_invitation($id);
    $second = issue_invitation($id);
    $anon = new Http($base);
    $choose = static fn (string $token, string $password): Response
        => $anon->submit('/invite.php', ['token' => $token, 'new' => $password, 'again' => $password]);
    assert_eq(403, $choose($first, 'first password')->status, 'replaced');
    assert_eq(400, $choose($second, 'short')->status, 'a bad password does not spend it');
    assert_eq(400, $choose($second, str_repeat('a', 73))->status, 'nor does one longer than bcrypt reads');
    assert_eq(200, $choose($second, 'second password')->status, 'accepted');
    assert_eq(403, $choose($second, 'third password')->status, 'already used');
    (new Http($base))->login('sec-once', 'second password');
    delete_account($id);
});

test('the page of an invitation knows whether it is still good, without spending it', function () use ($base) {
    $id = create_account('sec-asked');
    $token = issue_invitation($id);
    $c = new Http($base);
    preg_match('/name="csrf" value="([^"]+)"/', $c->get('/invite.php')->body, $m);
    $ask = static fn (string $token): array => (array) $c->post('/invite.php?check=1', ['csrf' => $m[1], 'token' => $token])->json();
    assert_eq('sec-asked', $ask($token)['username'] ?? null, 'whose it is');
    assert_contains('plus valable', $ask(str_repeat('a', 32))['refused'] ?? '', 'or that it is not');
    $without = $c->post('/invite.php?check=1', ['token' => $token]);
    assert_not_contains('sec-asked', $without->body, 'another site learns nothing');
    assert_eq('accepted', accept_invitation($token, 'a long password'), 'not spent');
    assert_true(isset($ask($token)['refused']), 'spent');
    delete_account($id);
});

test('an invitation that expired, or whose account is disabled, opens nothing', function () {
    $id = create_account('sec-lapsed');
    $token = issue_invitation($id);
    db()->exec('UPDATE users SET invite_expires = ' . (time() - 1) . " WHERE id = $id");
    assert_eq('bad_invitation', accept_invitation($token, 'a long password'), 'expired');
    $token = issue_invitation($id);
    db()->exec("UPDATE users SET disabled = 1 WHERE id = $id");
    assert_eq('bad_invitation', accept_invitation($token, 'a long password'), 'disabled');
    assert_eq('bad_invitation', accept_invitation('', 'a long password'), 'no token at all');
    delete_account($id);
});

test('a cancelled link opens nothing, and leaves the current password alone', function () use ($http, $account, $base) {
    [$id, $browser] = $account('sec-revoked');
    $token = issue_invitation($id);
    $http->submit('/invitations.php', ['action' => 'revoke', 'id' => $id]);
    assert_eq('bad_invitation', accept_invitation($token, 'another password'), 'refused');
    assert_eq(200, $browser->get('/index.php')->status, 'the session goes on');
    (new Http($base))->login('sec-revoked', 'a long password');
    delete_account($id);
});

test('two people using the same link at the same moment do not both get in', function () {
    $id = create_account('sec-shared');
    for ($round = 0; $round < 4; $round++) {
        $token = issue_invitation($id);
        $answers = at_once(
            'echo accept_invitation($argv[3], $argv[4]);',
            [[$token, 'first password'], [$token, 'second password'], [$token, 'third password']]
        );
        sort($answers);
        assert_eq(['accepted', 'bad_invitation', 'bad_invitation'], $answers, "round $round");
    }
    delete_account($id);
});

test('an administrator who is removed cannot come back through a link they issued', function () use ($http, $account) {
    foreach (['demote', 'disable', 'delete'] as $action) {
        [$bob, $browser] = $account('sec-bob', true);
        $alice = create_account('sec-alice', 'x', true);
        $browser->submit('/invitations.php', ['action' => 'invite', 'id' => $alice]);
        preg_match('/data-path="invite\.php#([\w-]+)"/', $browser->get('/invitations.php')->body, $m);
        $other = create_account('sec-other');
        $kept = issue_invitation($other, $alice);
        assert_true(find_invitation($m[1]) !== null, 'the link works at first');
        $http->submit('/users.php', ['action' => $action, 'id' => $bob]);
        assert_eq(null, find_invitation($m[1]), "no longer after \"$action\"");
        assert_true(find_invitation($kept) !== null, 'links issued by others are left alone');
        foreach ([$bob, $alice, $other] as $id) {
            delete_account($id);
        }
    }
});

test('a reset link somebody else asked for can be refused by its target', function () use ($account) {
    [$id, $admin] = $account('sec-target', true);
    $token = issue_invitation($id);
    assert_contains('value="revoke"', $admin->get('/invitations.php')->body, 'offered');
    $admin->submit('/invitations.php', ['action' => 'revoke', 'id' => $id]);
    assert_eq(null, find_invitation($token), 'cancelled');
    delete_account($id);
});

test('disabling an account cancels its link, and none can be issued until it is enabled', function () use ($http, $user_row) {
    $id = create_account('sec-closed');
    $token = issue_invitation($id);
    $http->submit('/users.php', ['action' => 'disable', 'id' => $id]);
    $http->submit('/invitations.php', ['action' => 'invite', 'id' => $id]);
    assert_contains('Rien n’a été modifié.', $http->get('/invitations.php')->body, 'refused, and said');
    $http->submit('/users.php', ['action' => 'enable', 'id' => $id]);
    assert_eq(null, $user_row($id)['invite_hash'], 'no link');
    assert_eq(null, find_invitation($token), 'and the old one does not come back');
    delete_account($id);
});

test('only a link that works is sent, and only to one address', function () use ($http) {
    $id = create_account('sec-mailed');
    $good = 'https://stash.example/invite.php#' . issue_invitation($id);
    $send = static function (string $link, string $email) use ($http): bool {
        @unlink('/tmp/stashbin-mail');
        $http->submit('/invitations.php', ['action' => 'send', 'user' => 'sec-mailed', 'link' => $link, 'email' => $email]);
        return is_file('/tmp/stashbin-mail');
    };
    assert_true($send($good, 'guest@example.org'), 'the real one');
    $spoiled = ['https://stash.example/invite.php#' . str_repeat('x', 32), 'javascript:' . $good, "$good\nmore", str_replace('invite.php', 'other.php', $good)];
    foreach ($spoiled as $link) {
        assert_true(!$send($link, 'guest@example.org'), $link);
        assert_contains('Ce lien n’est plus valable', $http->get('/invitations.php')->body, 'and the page says so');
    }
    foreach (['a@example.org, b@example.org', "a@example.org\nBcc: b@example.org"] as $email) {
        assert_true(!$send($good, $email), json_encode($email));
    }
    @unlink('/tmp/stashbin-mail');
    $http->post('/invitations.php', ['action' => 'send', 'link' => $good, 'email' => 'guest@example.org']);
    assert_true(!is_file('/tmp/stashbin-mail'), 'nor without the CSRF token');
    delete_account($id);
});

test('using a reset link closes the sessions the old password had opened', function () use ($account) {
    [$id, $browser] = $account('sec-reset');
    $token = issue_invitation($id);
    assert_eq(200, $browser->get('/index.php')->status, 'issuing the link changes nothing yet');
    assert_eq('accepted', accept_invitation($token, 'another password'), 'used');
    assert_eq(302, $browser->get('/index.php')->status, 'session closed');
    delete_account($id);
});

test('choosing a password by invitation needs the CSRF token', function () use ($base) {
    $id = create_account('sec-invite-csrf');
    $token = issue_invitation($id);
    $res = (new Http($base))->post('/invite.php', ['token' => $token, 'new' => 'a long password', 'again' => 'a long password']);
    assert_eq(403, $res->status, 'refused');
    assert_eq('accepted', accept_invitation($token, 'a long password'), 'and the invitation is intact');
    delete_account($id);
});

// ---------------------------------------------------------------------------
group('What administrators did');

test('each action on an account is in the log of the server, with who did it', function () use ($user, $pass) {
    $log = (string) tempnam(sys_get_temp_dir(), 'log');
    with_instance([], static function (string $at) use ($user, $pass): void {
        $admin = new Http($at);
        $admin->login($user, $pass);
        $admin->submit('/invitations.php', ['action' => 'create', 'username' => 'sec-logged']);
        $id = (int) db()->query("SELECT id FROM users WHERE username = 'sec-logged'")->fetchColumn();
        foreach (['invite', 'revoke'] as $action) {
            $admin->submit('/invitations.php', ['action' => $action, 'id' => $id]);
        }
        foreach (['promote', 'demote', 'disable', 'enable', 'delete'] as $action) {
            $admin->submit('/users.php', ['action' => $action, 'id' => $id]);
        }
    }, $log);
    $said = (string) file_get_contents($log);
    unlink($log);
    foreach (['created the account', 'issued a link', 'cancelled the link', '"promote"', '"demote"', '"disable"', '"enable"', '"delete"'] as $what) {
        assert_matches('/"' . preg_quote($user, '/') . '" .*' . preg_quote($what, '/') . '.*"sec-logged"/', $said, $what);
    }
});

// ---------------------------------------------------------------------------
group('Changing one\'s own password');

test('the current password is required, and failures count as failed sign-ins', function () use ($account) {
    [$id, $browser] = $account('sec-own');
    $change = static fn (string $current): Response
        => $browser->submit('/account.php', ['current' => $current, 'new' => 'a newer password', 'again' => 'a newer password']);
    $before = (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    assert_contains('actuel est incorrect', $change('wrong password')->body, 'refused');
    assert_true((int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn() > $before, 'counted');
    db()->exec('DELETE FROM login_attempts');
    assert_true(verify_credentials('sec-own', 'a long password') !== null, 'password unchanged');
    delete_account($id);
});

test('guessing the current password is cut short', function () use ($account) {
    [$id, $browser] = $account('sec-guess');
    $status = 0;
    for ($i = 0; $i < 12 && $status !== 429; $i++) {
        $status = $browser->submit('/account.php', ['current' => "guess $i", 'new' => 'a newer password', 'again' => 'a newer password'])->status;
    }
    $res = $browser->submit('/account.php', ['current' => 'a long password', 'new' => 'a newer password', 'again' => 'a newer password']);
    db()->exec('DELETE FROM login_attempts');
    assert_eq(429, $status, 'too many attempts');
    assert_eq((string) config()['login_window'], $res->header('Retry-After'), 'and for how long, even with the right one');
    delete_account($id);
});

test('changing it keeps this session and closes the others', function () use ($account, $base) {
    [$id, $here] = $account('sec-change');
    $there = new Http($base);
    $there->login('sec-change', 'a long password');
    $res = $here->submit('/account.php', ['current' => 'a long password', 'new' => 'a newer password', 'again' => 'a newer password']);
    assert_eq(302, $res->status, 'accepted');
    assert_eq(200, $here->get('/index.php')->status, 'still signed in here');
    assert_eq(302, $there->get('/index.php')->status, 'signed out there');
    delete_account($id);
});

test('a change of password is refused without the CSRF token, a match, or a decent password', function () use ($account, $user_row) {
    [$id, $browser] = $account('sec-refused');
    $before = $user_row($id)['pass_hash'];
    $good = ['current' => 'a long password', 'new' => 'a newer password', 'again' => 'a newer password'];
    assert_contains('Session expirée', $browser->post('/account.php', $good)->body, 'no token');
    foreach ([
        'ne correspondent pas' => ['again' => 'something else'],
        'au moins 8' => ['new' => 'short', 'again' => 'short'],
        'trop long' => ['new' => str_repeat('a', 73), 'again' => str_repeat('a', 73)],
    ] as $expected => $fields) {
        assert_contains($expected, $browser->submit('/account.php', $fields + $good)->body, $expected);
    }
    assert_eq($before, $user_row($id)['pass_hash'], 'never changed');
    delete_account($id);
});

test('a successful change withdraws a pending reset link, and is not counted as a failure', function () use ($account) {
    [$id, $browser] = $account('sec-changed');
    $token = issue_invitation($id);
    $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    $before = $count();
    $browser->submit('/account.php', ['current' => 'a long password', 'new' => 'a newer password', 'again' => 'a newer password']);
    assert_eq('bad_invitation', accept_invitation($token, 'yet another password'), 'the link is dead');
    assert_eq($before, $count(), 'nothing held against its owner');
    delete_account($id);
});
