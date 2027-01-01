<?php
// Accounts, from the command line and from the administration.
declare(strict_types=1);

group('Accounts from the command line — bin/user.php');

test('an account added with spaces around its name can sign in', function () use ($base) {
    [$code, $output] = run_cli('user.php', ['add', '  cli-spaces '], "a long password\n");
    assert_eq(0, $code, "created: $output");
    assert_eq(302, (new Http($base))->attemptLogin('cli-spaces', 'a long password')->status, 'signed in');
    assert_eq(0, run_cli('user.php', ['del', 'cli-spaces'])[0], 'stored under the trimmed name');
});

test('a password piped from a list written on Windows is the one that was written', function () {
    run_cli('user.php', ['add', 'cli-windows'], "a long password\r\n");
    $hash = (string) db()->query("SELECT pass_hash FROM users WHERE username = 'cli-windows'")->fetchColumn();
    assert_true(password_verify('a long password', $hash), 'without the end of the line');
    run_cli('user.php', ['del', 'cli-windows']);
});

test('a name that is nothing but spaces is refused', function () {
    [$code, $output] = run_cli('user.php', ['add', '   '], "a long password\n");
    assert_eq(1, $code, 'refused');
    assert_contains('empty', $output, 'for the right reason');
});

test('an existing name and an unreachable database are two different errors', function () use ($user) {
    [$code, $output] = run_cli('user.php', ['add', $user], "a long password\n");
    assert_eq(1, $code, 'a taken name is refused');
    assert_contains('already exists', $output, 'and named as such');

    // A path nobody can create, whichever engine the suite runs on.
    [$code, $output] = run_cli('user.php', ['add', 'cli-nowhere'], "a long password\n", [
        'STASHBIN_DB_DRIVER' => 'sqlite', 'STASHBIN_DB' => '/proc/nowhere/base.sqlite',
    ]);
    assert_eq(1, $code, 'a failure all the same');
    assert_not_contains('already exists', $output, 'but not blamed on the name');
    assert_contains('StashBin: ', $output, 'reported for what it is');
});

test('the first account is an administrator, the next ones are not', function () use ($user) {
    $admin = static fn (string $name): int
        => (int) db()->query('SELECT is_admin FROM users WHERE username = ' . db()->quote($name))->fetchColumn();
    assert_eq(1, $admin($user), 'the first');
    run_cli('user.php', ['add', 'cli-second'], "a long password\n");
    assert_eq(0, $admin('cli-second'), 'the second');
    foreach (['promote' => 1, 'demote' => 0] as $command => $expected) {
        assert_eq(0, run_cli('user.php', [$command, 'cli-second'])[0], $command);
        assert_eq($expected, $admin('cli-second'), "after $command");
    }
    run_cli('user.php', ['disable', 'cli-second']);
    assert_matches('/cli-second .*, disabled/', run_cli('user.php', ['list'])[1], 'shown in the list');
    run_cli('user.php', ['enable', 'cli-second']);
    assert_not_contains('disabled', run_cli('user.php', ['list'])[1], 'enabled again');
    assert_eq(0, run_cli('user.php', ['del', 'cli-second'])[0], 'deleted');
    [$code, $output] = run_cli('user.php', ['promote', 'cli-second']);
    assert_true($code !== 0 && str_contains($output, 'not found'), 'an unknown account is reported');
});

// Two secrets of an account, one of them without an end.
$two_secrets = static function (int $owner): array {
    $insert = db()->prepare('INSERT INTO pastes (id, payload, created, expires, owner_id, delete_hash) VALUES (?, ?, ?, ?, ?, ?)');
    $ids = ['left' . bin2hex(random_bytes(4)), 'left' . bin2hex(random_bytes(4))];
    foreach ([time() + 3600, null] as $i => $expires) {
        $insert->execute([$ids[$i], json_encode(sealed_payload()), time(), $expires, $owner, 'x']);
    }
    return $ids;
};
$left = static fn (array $ids): int
    => (int) db()->query("SELECT COUNT(*) FROM pastes WHERE id IN ('" . implode("', '", $ids) . "')")->fetchColumn();

test('the command line asks what becomes of the secrets before it deletes an account', function () use ($two_secrets, $left) {
    foreach (['--keep-secrets' => 2, '--delete-secrets' => 0] as $choice => $remaining) {
        $ids = $two_secrets(create_account('cli-leaving', 'x'));
        [$code, $said] = run_cli('user.php', ['del', 'cli-leaving']);
        assert_eq(1, $code, 'not without an answer');
        assert_contains('2 secret(s) that can still be read, 1 of them for ever', $said, 'how many');
        assert_eq(0, run_cli('user.php', ['del', 'cli-leaving', $choice])[0], $choice);
        assert_eq([$remaining, null], [$left($ids), known_username('cli-leaving')], $choice);
        db()->exec("DELETE FROM pastes WHERE id IN ('" . implode("', '", $ids) . "')");
    }
});

test('the command line does nothing with words it does not understand', function () {
    [$code, $said] = run_cli('user.php', ['add', 'cli-boss', '--admin'], "a long password\n");
    assert_eq([1, null], [$code, known_username('cli-boss')], 'no ordinary account in place of an administrator');
    assert_contains('promote', $said, 'what to do instead');
    assert_eq(1, run_cli('user.php', ['add', '--help'], "a long password\n")[0], 'nor one named after an option');
    $id = create_account('cli-local', password_hash('a long password', PASSWORD_DEFAULT));
    [$code, $said] = run_cli('user.php', ['unlink', 'cli-local'], "another password\n");
    assert_eq(1, $code, 'taken back from nobody');
    assert_contains('passwd', $said, 'what was probably meant');
    assert_true(verify_credentials('cli-local', 'a long password') !== null, 'and its password is the same');
    delete_account($id);
});

test('an instance without any account says how to create the first one, until it exists', function () {
    // This instance has accounts: another one, empty, is served beside it.
    $file = sys_get_temp_dir() . '/stashbin-empty-' . getmypid() . '.sqlite';
    $env = ['STASHBIN_DB_DRIVER' => 'sqlite', 'STASHBIN_DB' => $file];
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:8099', '-t', ROOT . '/public'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env + getenv()
    );
    try {
        for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', 8099)); $i++) {
            usleep(50_000);
        }
        $fresh = new Http('http://127.0.0.1:8099');
        $page = $fresh->get('/login.php');
        assert_eq(200, $page->status, 'served');
        assert_contains('php bin/user.php add &lt;nom&gt;', $page->body, 'the command is given');
        assert_not_contains('name="password"', $page->body, 'no form nobody could get through');
        assert_not_contains(ROOT, $page->body, 'without telling visitors where the files are');

        assert_eq(0, run_cli('user.php', ['add', 'first'], "a long password\n", $env)[0], 'the command works');
        $page = $fresh->get('/login.php')->body;
        assert_not_contains('bin/user.php', $page, 'the notice is gone');
        assert_contains('name="password"', $page, 'the form is back');
        $fresh->login('first', 'a long password');
        assert_eq(200, $fresh->get('/admin.php')->status, 'and that account is an administrator');
    } finally {
        proc_terminate($server);
        proc_close($server);
        array_map('unlink', glob($file . '*'));
    }
});

// ---------------------------------------------------------------------------
group('Administration');

$find = static function (string $name): array|false {
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$name]);
    $row = $stmt->fetch();
    $stmt->closeCursor();
    return $row;
};

test('an administrator creates an account, once per name', function () use ($http, $find) {
    $http->submit('/invitations.php', ['action' => 'create', 'username' => '  adm-new ']);
    assert_contains('Compte adm-new créé.', $http->get('/invitations.php')->body, 'confirmed');
    assert_eq(0, (int) $find('adm-new')['is_admin'], 'an ordinary one unless asked');
    $http->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-new']);
    assert_contains('déjà pris', $http->get('/invitations.php')->body, 'the same name is refused');
    $http->submit('/invitations.php', ['action' => 'create', 'username' => '   ']);
    assert_contains('Ce nom est vide', $http->get('/invitations.php')->body, 'an empty one too');
    $http->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-chief', 'admin' => '1']);
    assert_eq(false, $find('adm-chief'), 'an administrator is asked about first');
    assert_contains("Nommer adm-chief administrateur\u{A0}?", $http->get('/invitations.php')->body, 'by name');
    $http->submit('/invitations.php', ['action' => 'create-admin', 'username' => 'adm-chief']);
    assert_eq(1, (int) $find('adm-chief')['is_admin'], 'an administrator when asked');
    delete_account((int) $find('adm-new')['id']);
    delete_account((int) $find('adm-chief')['id']);
});

test('the invitations page lists what is still pending, and nothing else', function () use ($http) {
    $state = static function (string $name) use ($http): ?string {
        $found = preg_match(
            '/aria-label="' . $name . '" data-state="(\w+)"/',
            $http->get('/invitations.php')->body,
            $m
        );
        return $found === 1 ? $m[1] : null;
    };
    $new = create_account('adm-pending');
    $old = create_account('adm-known', 'x');
    assert_eq('none', $state('adm-pending'), 'an account nobody can sign in to');
    assert_eq(null, $state('adm-known'), 'nothing to say about one with a password');
    issue_invitation($new);
    issue_invitation($old);
    assert_eq('live', $state('adm-pending'), 'a first password');
    assert_eq('live', $state('adm-known'), 'and a reset');
    db()->exec('UPDATE users SET invite_expires = ' . (time() - 1) . " WHERE id IN ($new, $old)");
    assert_eq('lapsed', $state('adm-pending'), 'still waiting for a link');
    assert_eq(null, $state('adm-known'), 'an expired reset leaves the old password');
    issue_invitation($new);
    db()->exec("UPDATE users SET disabled = 1 WHERE id = $new");
    assert_eq('disabled', $state('adm-pending'), 'the link of a disabled account is not called live');
    delete_account($new);
    delete_account($old);
});

test('a link is renewed or cancelled from the invitations page', function () use ($http, $find) {
    $id = create_account('adm-renew');
    $first = issue_invitation($id);
    $http->submit('/invitations.php', ['action' => 'invite', 'id' => $id]);
    assert_true($find('adm-renew')['invite_hash'] !== hash('sha256', $first), 'replaced');
    assert_contains('Nouveau lien créé pour adm-renew', $http->get('/invitations.php')->body, 'confirmed');
    $http->submit('/invitations.php', ['action' => 'revoke', 'id' => $id]);
    assert_contains('Lien de adm-renew annulé', $http->get('/invitations.php')->body, 'cancelled');
    assert_eq([null, null], [$find('adm-renew')['invite_hash'], $find('adm-renew')['invite_expires']], 'nothing left of it');
    $http->submit('/invitations.php', ['action' => 'revoke', 'id' => $id]);
    assert_contains('Rien n’a été modifié.', $http->get('/invitations.php')->body, 'there was no link any more');
    delete_account($id);
});

// The parts of the message the stand-in mail program kept, or null.
$mailed = static function (): ?array {
    $raw = @file_get_contents('/tmp/stashbin-mail');
    if ($raw === false) {
        return null;
    }
    $raw = str_replace("\r\n", "\n", $raw);
    preg_match('/boundary="([^"]+)"/', $raw, $m);
    $parts = array_slice(explode('--' . $m[1], $raw), 1, 2);
    [$text, $html] = array_map(static fn (string $p): string => base64_decode(explode("\n\n", $p, 2)[1]), $parts);
    return ['head' => explode("\n\n", $raw, 2)[0], 'text' => $text, 'html' => $html];
};
$link_of = static function (string $body): string {
    preg_match('/id="invitation-link"[^>]* value="([^"]+)"/', $body, $m);
    return $m[1] ?? '';
};

test('no other language is offered next to a link shown only once', function () use ($http, $find, $link_of) {
    $http->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-language']);
    $page = $http->get('/invitations.php')->body;
    assert_true($link_of($page) !== '', 'the link is there');
    assert_not_contains('id="languages"', $page, 'following one would lose it');
    assert_contains('id="languages"', $http->get('/invitations.php')->body, 'back once it is gone');
    delete_account((int) $find('adm-language')['id']);
});

test('the link of a new user can be sent by email, and stays there to copy', function () use ($http, $find, $mailed, $link_of) {
    @unlink('/tmp/stashbin-mail');
    $http->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-mailed']);
    $link = $link_of($http->get('/invitations.php')->body);
    assert_eq(null, $mailed(), 'nothing leaves before it is asked for');
    $send = ['action' => 'send', 'user' => 'adm-mailed', 'link' => $link];
    $http->submit('/invitations.php', $send + ['email' => 'guest@example.org', 'locale' => 'en']);
    $page = $http->get('/invitations.php')->body;
    assert_contains('Lien de adm-mailed envoyé à guest@example.org.', $page, 'confirmed');
    assert_eq($link, $link_of($page), 'still there to copy');
    $message = $mailed();
    assert_contains('To: guest@example.org', $message['head'], 'recipient');
    assert_contains('From: StashBin <stashbin@example.org>', $message['head'], 'sender');
    assert_contains('Content-Type: multipart/alternative', $message['head'], 'two versions');
    assert_contains($link, $message['text'], 'plain text');
    assert_contains('href="' . $link . '"', $message['html'], 'HTML');
    assert_contains('Your account is ready', $message['text'], 'in the language picked for the reader');
    delete_account((int) $find('adm-mailed')['id']);
});

test('a message that cannot be sent is reported, and the link is not lost', function () use ($http, $find, $link_of) {
    $http->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-unsent']);
    $link = $link_of($http->get('/invitations.php')->body);
    $send = ['action' => 'send', 'user' => 'adm-unsent', 'link' => $link, 'locale' => 'fr'];
    foreach (['refused@example.org' => 'n’est pas parti', 'not an address' => 'n’est pas valide'] as $email => $expected) {
        $http->submit('/invitations.php', $send + ['email' => $email]);
        $page = $http->get('/invitations.php')->body;
        assert_contains($expected, $page, $email);
        assert_eq($link, $link_of($page), "$email: link kept");
        assert_contains('value="' . $email . '"', $page, 'and the address, to correct it');
    }
    delete_account((int) $find('adm-unsent')['id']);
});

test('without a sender configured, the link is there to copy and no email is offered', function () use ($http, $find) {
    with_instance(['STASHBIN_MAIL_FROM' => null], static function (string $base): void {
        $plain = new Http($base);
        $plain->login(getenv('STASHBIN_USER') ?: 'tester', getenv('STASHBIN_PASS') ?: 'testpassword');
        $plain->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-byhand']);
        $page = $plain->get('/invitations.php')->body;
        assert_contains('id="invitation-link"', $page, 'the link');
        assert_not_contains('id="send-invitation"', $page, 'and only the link');
    });
    delete_account((int) $find('adm-byhand')['id']);
});

test('two names cannot look the same, and either way of writing one signs in', function () use ($base, $http) {
    $id = create_account('Adm-Case', password_hash('a long password', PASSWORD_DEFAULT));
    $c = new Http($base);
    assert_eq(302, $c->attemptLogin('adm-CASE', 'a long password')->status, 'whatever the capitals');
    assert_contains('<span>Adm-Case</span>', $c->get('/index.php')->body, 'the same account');
    $http->submit('/invitations.php', ['action' => 'create', 'username' => 'adm-case']);
    assert_contains('déjà pris', $http->get('/invitations.php')->body, 'taken');
    foreach (["adm\u{200B}x", "adm\u{A0}x", "adm\u{202E}x", "adm\tx"] as $odd) {
        $http->submit('/invitations.php', ['action' => 'create', 'username' => $odd]);
        assert_contains('invisibles', $http->get('/invitations.php')->body, json_encode($odd));
    }
    // Two accounts from before this rule: each is reached as it is written.
    db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')->execute(['adm-case', 'x', time()]);
    assert_eq(['Adm-Case', 'adm-case', null], [known_username('Adm-Case'), known_username('adm-case'), known_username('ADM-CASE')], 'never one for the other');
    delete_account($id);
    delete_account((int) db()->query("SELECT id FROM users WHERE username = 'adm-case'")->fetchColumn());
});

test('deleting an account says what it leaves readable, and can destroy it', function () use ($http, $two_secrets, $left) {
    foreach (['delete' => 2, 'delete-all' => 0] as $action => $remaining) {
        $id = create_account('adm-leaving', 'x');
        $ids = $two_secrets($id);
        $page = $http->get('/users.php')->body;
        preg_match('/<dialog id="delete-' . $id . '".*?<\/dialog>/s', $page, $dialog);
        assert_contains("encore lisibles\u{A0}: 2, dont 1 pour toujours", $dialog[0], 'how many');
        assert_not_contains($ids[0], $page, 'never which');
        $http->submit('/users.php', ['action' => $action, 'id' => $id]);
        assert_contains('Compte adm-leaving supprimé', $http->get('/users.php')->body, $action);
        assert_eq($remaining, $left($ids), $action);
        db()->exec("DELETE FROM pastes WHERE id IN ('" . implode("', '", $ids) . "')");
    }
    $id = create_account('adm-empty', 'x');
    preg_match('/<dialog id="delete-' . $id . '".*?<\/dialog>/s', $http->get('/users.php')->body, $dialog);
    assert_not_contains('delete-all', $dialog[0], 'nothing to choose without secrets');
    delete_account($id);
});

test('disabling an account that has tokens asks first, since they do not come back', function () use ($http) {
    $id = create_account('adm-robot', 'x');
    assert_not_contains("id=\"disable-$id\"", $http->get('/users.php')->body, 'nothing is lost without any');
    create_token($id, 'script', null);
    $page = $http->get('/users.php')->body;
    assert_contains("id=\"disable-$id\"", $page, 'asked');
    assert_contains('supprimés pour de bon', $page, 'and told');
    $http->submit('/users.php', ['action' => 'disable', 'id' => $id]);
    assert_contains('ses tokens d’API supprimés', $http->get('/users.php')->body, 'and told again');
    delete_account($id);
});

test('whoever loses their rights takes their invitations with them, and the page says which', function () use ($http) {
    foreach (['demote', 'disable', 'delete'] as $action) {
        $issuer = create_account('adm-issuer', 'x', admin: true);
        $guest = create_account('adm-guest');
        $token = issue_invitation($guest, $issuer);
        $http->submit('/users.php', ['action' => $action, 'id' => $issuer]);
        $page = $http->get('/users.php')->body;
        assert_matches('/id="notice".*ne fonctionnent plus.*adm-guest/', $page, $action);
        assert_eq(null, find_invitation($token), "$action: and they do not");
        delete_account($guest);
        delete_account($issuer);
    }
});

test('a long list of accounts is searched, and comes in pages', function () use ($http) {
    $made = array_map(static fn (int $n): int => (int) create_account(sprintf('adm-many-%03d', $n), 'x'), range(1, 55));
    $shown = static fn (string $page): int => substr_count($page, '<article class="account');
    $first = $http->get('/users.php')->body;
    assert_eq(50, $shown($first), 'fifty at a time');
    assert_contains('rel="next"', $first, 'then the rest');
    assert_eq(200, $http->get('/users.php?page=99')->status, 'past the end');
    $found = $http->get('/users.php?q=MANY-01')->body;
    assert_eq(10, $shown($found), 'those whose name contains it, whatever the capitals');
    assert_contains('Aucun compte', $http->get('/users.php?q=%3Cb%3E')->body, 'or nobody');
    assert_not_contains('<b>', $http->get('/users.php?q=%3Cb%3E')->body, 'as text');
    $res = $http->submit('/users.php?q=many-01&page=1', ['action' => 'disable', 'id' => $made[0]]);
    assert_contains('q=many-01', (string) $res->header('Location'), 'an action comes back to the same list');
    array_map('delete_account', $made);
});

test('each action does what its button says', function () use ($http, $find) {
    $id = create_account('adm-target', 'x');
    foreach ([['promote', 'is_admin', 1], ['demote', 'is_admin', 0], ['disable', 'disabled', 1], ['enable', 'disabled', 0]]
        as [$action, $column, $expected]) {
        $http->submit('/users.php', ['action' => $action, 'id' => $id]);
        assert_eq($expected, (int) $find('adm-target')[$column], $action);
    }
    $http->submit('/users.php', ['action' => 'nonsense', 'id' => $id]);
    assert_contains('Rien n’a été modifié.', $http->get('/users.php')->body, 'an unknown action is reported');
    $http->submit('/users.php', ['action' => 'delete', 'id' => $id]);
    assert_eq(false, $find('adm-target'), 'deleted');
});

test('deleting an account keeps its links alive and forgets its history', function () use ($http, $base) {
    $id = create_account('adm-gone', password_hash('a long password', PASSWORD_DEFAULT));
    $owner = new Http($base);
    $token = $owner->login('adm-gone', 'a long password');
    $live = $owner->createSecret([], $token)->json()['id'];
    $finished = $owner->createSecret(['burn' => true], $token)->json()['id'];
    $owner->get('/api.php?id=' . $live);
    $owner->get('/api.php?id=' . $finished);
    $http->submit('/users.php', ['action' => 'delete', 'id' => $id]);
    assert_eq(200, (new Http($base))->get('/api.php?id=' . $live)->status, 'the link still opens');
    $count = static fn (string $sql): int => (int) db()->query($sql)->fetchColumn();
    assert_eq(0, $count('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($finished)), 'finished entry gone');
    assert_eq(0, $count('SELECT COUNT(*) FROM paste_reads WHERE paste_id = ' . db()->quote($live)), 'access log gone');
    assert_eq(302, $owner->get('/index.php')->status, 'session closed');
});

test('signing in is remembered as the last sign-in', function () use ($base, $find) {
    $id = create_account('adm-seen', password_hash('a long password', PASSWORD_DEFAULT));
    assert_eq(null, $find('adm-seen')['last_login'], 'never at first');
    (new Http($base))->login('adm-seen', 'a long password');
    assert_true(abs(time() - (int) $find('adm-seen')['last_login']) <= 5, 'then dated');
    delete_account($id);
});

test('the health page suggests cron until it runs, and notices when it stops', function () use ($http) {
    $level = static function () use ($http): string {
        preg_match('/data-check="cron" data-level="(\w+)"/', $http->get('/admin.php')->body, $m);
        return $m[1] ?? 'missing';
    };
    db()->exec("DELETE FROM milestones WHERE name = 'purge_cron'");
    assert_eq('warn', $level(), 'never ran');
    assert_contains('/bin/purge.php', $http->get('/admin.php')->body, 'the line to copy is there');
    run_cli('purge.php');
    assert_eq('ok', $level(), 'ran');
    assert_not_contains('id="cron-advice"', $http->get('/admin.php')->body, 'nothing left to suggest');
    db()->exec('UPDATE milestones SET at = ' . (time() - 2 * 86400) . " WHERE name = 'purge_cron'");
    assert_eq('error', $level(), 'stopped');
});

test('a purge by a visit is not mistaken for cron', function () use ($http, $token) {
    db()->exec('DELETE FROM milestones');
    $http->createSecret([], $token);
    assert_true(last_milestone('purge_web') !== null, 'the visit is noted');
    assert_eq(null, last_milestone('purge_cron'), 'as a visit');
});

test('the purge can be run from the page', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    db()->exec('UPDATE pastes SET expires = ' . (time() - 60) . ' WHERE id = ' . db()->quote($id));
    assert_contains("Secrets expirés à effacer\u{A0}: 1", $http->get('/admin.php')->body, 'announced');
    $http->post('/admin.php', ['action' => 'purge']);
    assert_contains("Secrets expirés à effacer\u{A0}: 1", $http->get('/admin.php')->body, 'not without the CSRF token');
    $res = $http->submit('/admin.php', ['action' => 'purge']);
    assert_eq(302, $res->status, 'done');
    assert_contains("Secrets effacés\u{A0}: 1", $http->get('/admin.php')->body, 'one wiped');
    assert_not_contains('Secrets effacés', $http->get('/admin.php?purged=42')->body, 'said once, and never on the word of a link');
    $payload = db()->query('SELECT payload FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq('', $payload, 'ciphertext gone');
});

test('the overview names the engine, and a size', function () use ($http) {
    $page = $http->get('/admin.php')->body;
    $names = ['mysql' => '/(MariaDB|MySQL) \d/', 'pgsql' => '/PostgreSQL \d/', 'sqlite' => '/SQLite 3\./'];
    assert_matches($names[db()->getAttribute(PDO::ATTR_DRIVER_NAME)], $page, 'engine');
    assert_matches('/\d+(\.\d)? [KM]iB/', $page, 'size');
});

test('bin/user.php changes a password, and the old one stops working', function () {
    $id = create_account('adm-cli', password_hash('the old password', PASSWORD_DEFAULT));
    [$code, $said] = run_cli('user.php', ['passwd', 'adm-cli'], "the new password\n");
    assert_eq(0, $code, $said);
    assert_eq(null, verify_credentials('adm-cli', 'the old password'), 'old one refused');
    assert_true(verify_credentials('adm-cli', 'the new password') !== null, 'new one accepted');
    assert_eq(1, run_cli('user.php', ['passwd', 'adm-cli'], "short\n")[0], 'a short one is an error');
    delete_account($id);
});

test('bin/user.php reports an unknown command, or a missing name, as an error', function () {
    foreach ([['nonsense'], ['add'], ['passwd'], ['del'], ['promote'], ['del', 'nobody-by-that-name']] as $arguments) {
        [$code, $said] = run_cli('user.php', $arguments);
        assert_eq(1, $code, implode(' ', $arguments));
        assert_true($said !== '', 'with an explanation');
    }
    assert_eq(0, run_cli('user.php', ['help'])[0], 'asking for help is not one');
});
