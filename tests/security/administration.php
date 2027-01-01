<?php
// The administration, closed to everyone but administrators.
declare(strict_types=1);

group('Administration');

test('the administration is closed to visitors and to ordinary accounts', function () use ($base, $account) {
    [$id, $ordinary] = $account('sec-ordinary');
    foreach (['/admin.php', '/users.php', '/invitations.php'] as $page) {
        $res = (new Http($base))->get($page);
        assert_eq(302, $res->status, "$page, visitor");
        assert_contains('login.php', (string) $res->header('Location'), 'sent to sign in');
        $res = $ordinary->get($page);
        assert_eq(302, $res->status, "$page, ordinary account");
        assert_contains('index.php', (string) $res->header('Location'), 'sent away');
        assert_eq('', $res->body, 'with nothing on the page');
    }
    assert_not_contains('admin.php', $ordinary->get('/index.php')->body, 'nor is it advertised');
    delete_account($id);
});

test('an ordinary account cannot post what the pages would not show it', function () use ($account, $user_row) {
    [$id, $ordinary] = $account('sec-climber');
    $csrf = $ordinary->csrfToken();
    $ordinary->post('/users.php', ['csrf' => $csrf, 'action' => 'promote', 'id' => $id]);
    $ordinary->post('/invitations.php', ['csrf' => $csrf, 'action' => 'create-admin', 'username' => 'sec-smuggled']);
    assert_eq(0, (int) $user_row($id)['is_admin'], 'not promoted');
    assert_eq(0, (int) db()->query("SELECT COUNT(*) FROM users WHERE username = 'sec-smuggled'")->fetchColumn(), 'nothing created');
    delete_account($id);
});

test('an administrator action needs the CSRF token', function () use ($http, $account, $user_row) {
    [$id] = $account('sec-csrf');
    $post = static function (string $page, string $action) use ($http, $id): void {
        $http->post($page, ['action' => $action, 'id' => $id]);
        $http->post($page, ['csrf' => 'wrong', 'action' => $action, 'id' => $id]);
    };
    foreach (['delete', 'disable', 'promote'] as $action) {
        $post('/users.php', $action);
    }
    $post('/invitations.php', 'invite');
    $row = $user_row($id);
    assert_true($row !== false, 'still there');
    assert_eq([0, 0, null], [(int) $row['is_admin'], (int) $row['disabled'], $row['invite_hash']], 'untouched');
    issue_invitation($id);
    $post('/invitations.php', 'revoke');
    assert_true($user_row($id)['invite_hash'] !== null, 'nor is a link cancelled');
    delete_account($id);
});

test('a right that is withdrawn stops at the next request', function () use ($http, $account) {
    [$id, $second] = $account('sec-demoted', true);
    assert_eq(200, $second->get('/admin.php')->status, 'administrator at first');
    $http->submit('/users.php', ['action' => 'demote', 'id' => $id]);
    assert_eq(302, $second->get('/admin.php')->status, 'no longer, in the same session');
    delete_account($id);
});

test('disabling an account closes its sessions and refuses its password', function () use ($http, $base, $account) {
    [$id, $closed] = $account('sec-disabled');
    $http->submit('/users.php', ['action' => 'disable', 'id' => $id]);
    assert_eq(302, $closed->get('/index.php')->status, 'session closed');
    $res = (new Http($base))->attemptLogin('sec-disabled', 'a long password');
    assert_eq(200, $res->status, 'sign-in refused');
    assert_contains('Identifiants incorrects', $res->body, 'with the words used for a wrong password');
    $http->submit('/users.php', ['action' => 'enable', 'id' => $id]);
    (new Http($base))->login('sec-disabled', 'a long password');
    assert_eq(302, $closed->get('/index.php')->status, 'enabling it again does not reopen the old session');
    delete_account($id);
});

test('nobody can act on their own account, so an administrator always remains', function () use ($http, $user, $user_row) {
    $self = (int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn();
    foreach (['demote', 'disable', 'delete'] as $action) {
        $http->submit('/users.php', ['action' => $action, 'id' => $self]);
        assert_true(!manage_account($self, $self, $action), "$action refused by the function too");
    }
    $http->submit('/invitations.php', ['action' => 'invite', 'id' => $self]);
    assert_eq(null, $user_row($self)['invite_hash'], 'nor hand themselves a reset link');
    assert_eq(200, $http->get('/admin.php')->status, 'still an administrator');
});

test('two administrators demoting each other at the same moment leave one', function () use ($user_row) {
    $a = create_account('sec-duel-a', 'x', true);
    $b = create_account('sec-duel-b', 'x', true);
    for ($round = 0; $round < 8; $round++) {
        db()->exec("UPDATE users SET is_admin = 1 WHERE id IN ($a, $b)");
        at_once('manage_account((int) $argv[3], (int) $argv[4], "demote");', [[$a, $b], [$b, $a]]);
        $left = (int) $user_row($a)['is_admin'] + (int) $user_row($b)['is_admin'];
        assert_eq(1, $left, "round $round");
    }
    delete_account($a);
    delete_account($b);
});

test('the administration shows how many secrets an account has, never which', function () use ($http, $account) {
    [$id, $owner] = $account('sec-private');
    $secret = $owner->createSecret()->json()['id'];
    $owner->request('GET', '/api.php?id=' . $secret, null, ['User-Agent' => 'SomeReader/1.0']);
    db()->exec("UPDATE paste_reads SET ip = '203.0.113.77' WHERE agent = 'SomeReader/1.0'");
    $pages = $http->get('/users.php')->body . $http->get('/invitations.php')->body . $http->get('/admin.php')->body;
    assert_contains("Secrets\u{A0}: 1 actifs, 1 au total", $pages, 'the total');
    assert_not_contains($secret, $pages, 'not the identifier');
    assert_not_contains('203.0.113.77', $pages, 'nor who read it');
    assert_not_contains('SomeReader', $pages, 'nor with what');
    delete_account($id);
});

test('no hash, invitation or database password appears in the administration', function () use ($http, $user_row, $account) {
    [$id] = $account('sec-hashes');
    $token = issue_invitation($id);
    $row = $user_row($id);
    $database = db_settings(config()['db']);
    $database = $database['path'] ?? $database['host'];
    $pages = $http->get('/users.php')->body . $http->get('/invitations.php')->body . $http->get('/admin.php')->body;
    foreach ([$row['pass_hash'], $row['invite_hash'], $token, 'pass_hash', $database] as $sensitive) {
        assert_not_contains($sensitive, $pages, 'not shown');
    }
    delete_account($id);
});

test('the status page counts the secrets that never end', function () use ($http) {
    $insert = db()->prepare('INSERT INTO pastes (id, payload, created, expires, delete_hash) VALUES (?, ?, ?, NULL, ?)');
    $insert->execute(['sec-endless', '{}', time(), 'x']);
    assert_matches('/id="endless"[^>]*>dont \d+ sans expiration/', $http->get('/admin.php')->body, 'a total, and nothing else');
    db()->exec("DELETE FROM pastes WHERE id = 'sec-endless'");
});
