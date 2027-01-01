<?php
// Signing in with the company's directory. Played against OpenLDAP, then
// against Samba as an Active Directory: see tests/run.sh.
declare(strict_types=1);

require __DIR__ . '/lib.php';
require dirname(__DIR__) . '/src/bootstrap.php';

$base = getenv('STASHBIN_URL') ?: 'http://127.0.0.1';
$user = getenv('STASHBIN_USER') ?: 'tester';
$pass = getenv('STASHBIN_PASS') ?: 'testpassword';
$ad = getenv('STASHBIN_LDAP_TYPE') === 'ad';

// The directory's own administrator, who does here what happens in a company.
$settings = ldap_settings(config());
$boss = ldap_dial($settings);
ldap_bind($boss, $ad ? 'Administrator@example.org' : 'cn=root,dc=example,dc=org', $ad ? 'Admin-pass-1' : 'rootpassword');
$dn = static fn (string $who): string => $ad ? "CN=$who,CN=Users,DC=example,DC=org" : "uid=$who,ou=people,dc=example,dc=org";
$secret = static fn (string $password): array => $ad
    ? ['unicodePwd' => iconv('UTF-8', 'UTF-16LE', "\"$password\"")]
    : ['userPassword' => $password];
$group = static function (string $change, string $who) use ($boss, $settings, $dn): void {
    $function = $change === 'join' ? 'ldap_mod_add' : 'ldap_mod_del';
    assert_true($function($boss, $settings['group'], ['member' => $dn($who)]), "$who: $change " . ldap_error($boss));
};
$hire = static function (string $who, string $password) use ($boss, $ad, $dn, $secret): void {
    $entry = $ad
        ? ['objectClass' => 'user', 'sAMAccountName' => $who, 'userAccountControl' => '512']
        : ['objectClass' => 'inetOrgPerson', 'uid' => $who, 'cn' => $who, 'sn' => $who];
    assert_true(ldap_add($boss, $dn($who), $entry + $secret($password)), "$who: " . ldap_error($boss));
};

$sign_in = static function (string $name, string $password, bool $remember = false, ?string $at = null) use ($base): array {
    db()->exec('DELETE FROM login_attempts');
    $browser = new Http($at ?? $base);
    preg_match('/name="csrf" value="([^"]+)"/', $browser->get('/login.php')->body, $m);
    $fields = ['csrf' => $m[1] ?? '', 'username' => $name, 'password' => $password] + ($remember ? ['remember' => '1'] : []);
    return [$browser->post('/login.php', http_build_query($fields)), $browser];
};
$is_in = static fn (Http $browser): bool => $browser->get('/secrets.php')->status === 200;
$row = static function (string $name): array|false {
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$name]);
    return $stmt->fetch();
};
// As if the directory had last been asked this long ago.
$age = static function (string $name, int $seconds): void {
    db()->prepare('UPDATE users SET verified = ? WHERE username = ?')->execute([time() - $seconds, $name]);
    db()->exec("DELETE FROM milestones WHERE name = 'directory_down'");
};
$gone = ['STASHBIN_LDAP_URI' => 'ldaps://127.0.0.1:1'];

group($ad ? 'Active Directory' : 'LDAP');

test('the password of the directory opens an account here, and is not kept', function () use ($sign_in, $is_in, $row) {
    [$answer, $alice] = $sign_in('alice', 'Alice-pass-1');
    assert_eq(302, $answer->status, 'signed in');
    assert_true($is_in($alice), 'and may open the inventory');
    $account = $row('alice');
    assert_eq(['ldap', 0], [$account['source'], (int) $account['is_admin']], 'an ordinary account, of the directory');
    assert_eq(false, password_verify('Alice-pass-1', $account['pass_hash']), 'its password is not stored');
    assert_true(str_starts_with($account['pass_hash'], 'directory:'), 'what stands there is no hash');
});

test('a wrong password, an empty one and an unknown name get the same answer', function () use ($sign_in, $is_in) {
    foreach ([['alice', 'wrong'], ['alice', ''], ['alice', "Alice-pass-1\0"], ['nobody', 'Alice-pass-1'], ['', 'x']] as [$name, $password]) {
        [$answer, $browser] = $sign_in($name, $password);
        assert_contains('Identifiants incorrects.', $answer->body, json_encode([$name, $password]));
        assert_eq(false, $is_in($browser), 'not signed in');
    }
});

test('what is typed cannot rewrite the question asked to the directory', function () use ($sign_in, $is_in) {
    foreach (['*', 'ali*', 'alice)(cn=*', '*)(|(cn=*', "alice\0x", "ali\xffce", 'nobody)(|(uid=alice'] as $name) {
        assert_eq(false, $is_in($sign_in($name, 'Alice-pass-1')[1]), json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE));
    }
});

test('somebody outside the group is refused, right password or not', function () use ($sign_in, $is_in, $row) {
    [$answer, $carol] = $sign_in('carol', 'Carol-pass-1');
    assert_contains('Identifiants incorrects.', $answer->body, 'refused');
    assert_eq([false, false], [$is_in($carol), $row('carol')], 'and no account is opened');
});

test('a refusal is explained to the administrator, in the log, and to nobody else', function () use ($sign_in, $pass, $user, $ad, $boss, $dn, $settings) {
    if ($ad) {
        assert_true(ldap_mod_replace($boss, $dn('bob'), ['pwdLastSet' => '0']), ldap_error($boss));
    }
    $log = (string) tempnam(sys_get_temp_dir(), 'log');
    $pages = [];
    with_instance([], static function (string $base) use ($sign_in, $user, $ad, &$pages): void {
        foreach ([['carol', 'Carol-pass-1'], ['carol', 'wrong'], ['ghost', 'x'], [$user, 'wrong'], ...($ad ? [['bob', 'Bob-pass-1']] : [])] as [$name, $password]) {
            preg_match('/<p class="error"[^>]*>(.*?)<\/p>/s', $sign_in($name, $password, at: $base)[0]->body, $m);
            $pages[] = $m[1];
        }
    }, $log);
    assert_eq(1, count(array_unique($pages)), 'the same words for all: ' . implode(' | ', array_unique($pages)));
    assert_contains('peut-être à renouveler', html_entity_decode($pages[0]), 'which say where to look');
    $said = (string) file_get_contents($log);
    assert_contains('"carol" gave the right password, but is not in the group', $said, 'outside the group');
    assert_eq(1, substr_count($said, '"carol" gave'), 'only for the right password');
    assert_contains("sign-in refused for \"$user\" from 127.0.0.1, with an account created here", $said, 'a namesake');
    assert_not_contains('ghost', $said, 'not a name that is nobody\'s');
    if ($ad) {
        assert_contains('turns "bob" away: they have to change their password first', $said, 'a password to change');
        ldap_mod_replace($boss, $dn('bob'), ['pwdLastSet' => '-1']);
    }
});

test('the group of administrators makes one', function () use ($sign_in, $row) {
    [, $bob] = $sign_in('bob', 'Bob-pass-1');
    assert_eq(200, $bob->get('/admin.php')->status, 'the administration opens');
    assert_eq(1, (int) $row('bob')['is_admin'], 'marked as one');
});

test('the first person of the directory to arrive does not become administrator', function () {
    db()->beginTransaction();
    try {
        db()->exec('DELETE FROM users');
        $person = ['source' => 'ldap', 'id' => 'ab', 'name' => 'first', 'stamp' => '1', 'member' => true, 'admin' => false];
        assert_eq(0, (int) record_person($person)['is_admin'], 'an ordinary account');
    } finally {
        db()->rollBack();
    }
});

test('one person has one account, however the name is typed', function () use ($sign_in, $is_in, $ad) {
    $count = count_accounts();
    foreach (['ALICE', 'Alice', ...($ad ? ['alice@example.org', 'EXAMPLE\\alice'] : [])] as $name) {
        assert_true($is_in($sign_in($name, 'Alice-pass-1')[1]), $name);
    }
    assert_eq($count, count_accounts(), 'no other account');
});

test('failures count against the person, however the name is typed', function () use ($sign_in, $base) {
    $sign_in('nobody', 'x');
    $codes = [];
    foreach (['alice', 'ALICE', 'Alice', 'aLice', 'alIce', 'alicE'] as $name) {
        $browser = new Http($base);
        preg_match('/name="csrf" value="([^"]+)"/', $browser->get('/login.php')->body, $m);
        $codes[] = $browser->post('/login.php', http_build_query(['csrf' => $m[1], 'username' => $name, 'password' => 'no']))->status;
    }
    assert_eq([200, 200, 200, 200, 429, 429], $codes, 'four, then none');
    db()->exec('DELETE FROM login_attempts');
});

test('the limit does not tell who exists, nor does the time taken', function () use ($base, $user, $ad) {
    $names = ['alice', 'ghost', $user, ...($ad ? ['ghost2@example.org'] : [])];
    foreach ($names as $name) {
        db()->exec('DELETE FROM login_attempts');
        $codes = [];
        foreach (range(1, 6) as $try) {
            $typed = $try % 2 === 0 ? $name : strtoupper($name);
            $codes[] = (new Http($base))->attemptLogin($try === 6 ? explode('@', $typed)[0] : $typed, 'no')->status;
        }
        assert_eq([200, 200, 200, 200, 429, 429], $codes, $name);
    }
    // Through no page, which takes longer than what is measured.
    $took = static function (string $name, string $password): float {
        $all = [];
        foreach (range(1, 9) as $i) {
            db()->exec('DELETE FROM login_attempts');
            $started = hrtime(true);
            directory_sign_in($name, $password, false);
            $all[] = (hrtime(true) - $started) / 1e6;
        }
        sort($all);
        return $all[4];
    };
    // Samba takes longer itself over somebody, whose failure it writes down.
    foreach ($ad ? [] : ['wrong', ''] as $password) {
        // A machine that is busy with something else gets three chances.
        for ($i = 0; $i < 3 && ($i === 0 || min($times) < 0.75 * max($times)); $i++) {
            $times = [$took('alice', $password), $took('ghost', $password)];
        }
        assert_true(min($times) >= 0.75 * max($times), sprintf('"%s": %.1f ms for somebody, %.1f for nobody', $password, ...$times));
    }
    db()->exec('DELETE FROM login_attempts');
});

test('an enormous password is a wrong one, for anybody', function () use ($base) {
    // Servers hang up on it, which used to pass for a breakdown: only for those who exist.
    foreach (['alice', 'ghost'] as $name) {
        db()->exec('DELETE FROM login_attempts');
        $codes = array_map(static fn (): int => (new Http($base))->attemptLogin($name, str_repeat('x', 300_000))->status, range(1, 5));
        assert_eq([200, 200, 200, 200, 429], $codes, "$name: refused, and counted");
    }
    db()->exec('DELETE FROM login_attempts');
});

test('somebody with an account here gets in with the right password, whatever was guessed at their name', function () use ($base, $user, $pass) {
    db()->exec('DELETE FROM login_attempts');
    $try = static fn (string $password): int => (new Http($base))->attemptLogin($user, $password)->status;
    assert_eq([200, 200, 200, 200, 429, 302, 200], array_map($try, ['a', 'b', 'c', 'd', 'e', $pass, 'f']), 'and starts again from zero');
    db()->exec('DELETE FROM login_attempts');
});

test('guesses spread over hours do not lock anybody out of their computer', function () use ($base, $ad, $boss, $dn, $settings) {
    // The directory forgets after a pause without a failure, not after a while.
    $try = static fn (string $password): Response => (new Http($base))->attemptLogin('alice', $password);
    $older = static fn (int $seconds) => db()->prepare('UPDATE login_attempts SET at = at - ?')->execute([$seconds]);
    $counted = static fn (): int => (int) (ldap_get_entries($boss, ldap_read($boss, $dn('alice'), '(objectClass=*)', ['badpwdcount']))[0]['badpwdcount'][0] ?? 0);
    // Nothing is counted while nothing locks.
    $locks = static fn (int $threshold): bool => !$ad || ldap_mod_replace($boss, 'DC=example,DC=org', ['lockoutThreshold' => [(string) $threshold]]);
    assert_true($locks(5), 'the domain locks an account at the fifth failure');
    assert_eq(302, $try('Alice-pass-1')->status, 'from zero');
    for ($i = 1; $i <= 4; $i++) {
        assert_eq(200, $try('no')->status, "failure $i");
        $older($settings['lockout_reset'] * 60 - 10);
    }
    $res = $try('no');
    assert_eq([429, '7260'], [$res->status, $res->header('Retry-After')], 'the fifth is not passed on, however late');
    assert_contains('121 minutes', $res->body, 'and the wait is said');
    assert_true(!$ad || $counted() === 4, 'the directory has counted four');
    $older(110);
    assert_eq(302, $try('Alice-pass-1')->status, 'it is once the directory has had its pause');
    db()->exec('DELETE FROM login_attempts');

    foreach (['no', 'no', 'no', 'Alice-pass-1', 'no', 'no', 'no', 'no'] as $password) {
        $codes[] = $try($password)->status;
    }
    assert_eq([200, 200, 200, 302, 200, 200, 200, 200], $codes, 'the right password sets both counts back to zero');
    assert_true(!$ad || $counted() === 4, 'the directory agrees');
    db()->exec('DELETE FROM login_attempts');
    assert_eq(302, $try('Alice-pass-1')->status, 'nobody was locked out');
    $locks(0);
});

test('an account created here is never taken over by its namesake', function () use ($sign_in, $is_in, $group, $row) {
    create_account('carol', password_hash('her own password', PASSWORD_DEFAULT));
    $group('join', 'carol');
    assert_eq(false, $is_in($sign_in('carol', 'Carol-pass-1')[1]), 'the password of the directory does not open it');
    assert_eq(false, $is_in($sign_in('CAROL', 'Carol-pass-1')[1]), 'nor another spelling');
    assert_eq(false, $is_in($sign_in('EXAMPLE\\carol', 'Carol-pass-1')[1]), 'nor the one of Windows');
    assert_true($is_in($sign_in('carol', 'her own password')[1]), 'its own still does');
    assert_eq('local', $row('carol')['source'], 'and it stays ours');
});

test('it can be handed over, with its secrets, and taken back', function () use ($sign_in, $is_in, $row) {
    $id = (int) $row('carol')['id'];
    assert_eq(0, run_cli('user.php', ['link', 'carol'])[0], 'handed over');
    assert_eq(false, $is_in($sign_in('carol', 'her own password')[1]), 'the old password is dead');
    assert_true($is_in($sign_in('carol', 'Carol-pass-1')[1]), 'the one of the directory opens it');
    assert_eq($id, (int) $row('carol')['id'], 'the same account');
    assert_eq(1, run_cli('user.php', ['passwd', 'carol'], "another password\n")[0], 'no password can be set on it');
    assert_eq(0, run_cli('user.php', ['unlink', 'carol'], "another password\n")[0], 'taken back');
    assert_true($is_in($sign_in('carol', 'another password')[1]), 'with a password of its own');
    delete_account($id);
});

test('its password is not ours to change, reset or invite for', function () use ($sign_in, $row, $user, $pass) {
    [, $alice] = $sign_in('alice', 'Alice-pass-1');
    $page = $alice->get('/account.php')->body;
    assert_not_contains('name="new"', $page, 'no form');
    preg_match('/name="csrf" value="([^"]+)"/', $alice->get('/tokens.php')->body, $m);
    $alice->post('/account.php', http_build_query(['csrf' => $m[1] ?? '', 'current' => 'Alice-pass-1', 'new' => 'long enough', 'again' => 'long enough']));
    assert_true(str_starts_with($row('alice')['pass_hash'], 'directory:'), 'nor by sending it anyway');
    $admin = (int) $row($user)['id'];
    $target = (int) $row('alice')['id'];
    assert_eq(null, invite_account($admin, $target), 'no link to choose one');
    assert_eq(false, manage_account($admin, $target, 'promote'), 'the directory names the administrators');
    assert_eq(0, (int) $row('alice')['is_admin'], 'nothing changed');
});

test('somebody disabled here stays out', function () use ($sign_in, $is_in, $row) {
    [, $alice] = $sign_in('alice', 'Alice-pass-1');
    change_account((int) $row('alice')['id'], 'disable');
    assert_eq([false, false], [$is_in($alice), $is_in($sign_in('alice', 'Alice-pass-1')[1])], 'before and after');
    change_account((int) $row('alice')['id'], 'enable');
});

test('a program can sign in too', function () use ($base) {
    db()->exec('DELETE FROM login_attempts');
    $try = static fn (string $password): int => (new Http($base))->request('POST', '/api.php', '{}', [
        'Authorization' => 'Basic ' . base64_encode("alice:$password"), 'Content-Type' => 'application/json',
    ])->status;
    assert_eq([400, 401], [$try('Alice-pass-1'), $try('wrong')], 'past the door, then not');
});

group('Leaving the company');

test('leaving the group closes sessions, "stay signed in" and tokens', function () use ($sign_in, $is_in, $row, $age, $group, $user, $pass) {
    [, $alice] = $sign_in('alice', 'Alice-pass-1', remember: true);
    $id = (int) $row('alice')['id'];
    $token = create_token($id, 'backup', null);
    $group('leave', 'alice');
    assert_true($is_in($alice), 'still in while the last answer is recent');
    $age('alice', 1000);
    assert_eq(false, $is_in($alice), 'out at the next check');
    assert_eq(false, $is_in($alice), 'and "stay signed in" does not bring it back');
    assert_eq(null, token_owner($token), 'the token opens nothing');
    assert_eq(false, $is_in($sign_in('alice', 'Alice-pass-1')[1]), 'nor does the password');
    [, $admin] = $sign_in($user, $pass);
    assert_matches('/alice.*?Accès fermé.*?Accès fermé le <time/s', $admin->get('/users.php?q=alice')->body, 'and the administrator can see it');
    assert_matches('/^alice .*access closed on/m', run_cli('user.php', ['list'])[1], 'on the command line too');
    $group('join', 'alice');
    assert_true($is_in($sign_in('alice', 'Alice-pass-1')[1]), 'back in the group, back in');
    assert_eq([$id, null], [(int) $row('alice')['id'], $row('alice')['left_at']], 'to the same account');
    assert_true(token_owner($token) !== null, 'and its scripts go on');
    assert_eq(false, $is_in($alice), 'but not what was closed');
});

test('a token stops by itself, without anybody signing in', function () use ($sign_in, $row, $age, $group) {
    $sign_in('alice', 'Alice-pass-1');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    $age('alice', 1000);
    assert_true(token_owner($token) !== null, 'works while she is there');
    $group('leave', 'alice');
    $age('alice', 1000);
    assert_eq(null, token_owner($token), 'and no longer');
    $group('join', 'alice');
    assert_eq(null, token_owner($token), 'the answer holds as long as any other');
    $age('alice', 1000);
    assert_true(token_owner($token) !== null, 'and the next one brings it back');
});

test('an account closed in the directory is out', function () use ($sign_in, $is_in, $age, $boss, $ad, $dn, $hire, $group) {
    $past = (string) ((time() - 3600 + 11_644_473_600) * 10_000_000);
    $set = static fn (string $what, string $value): callable
        => static fn (): bool => ldap_mod_replace($boss, $dn('alice'), [$what => $value]);
    // LDAP has no common way to disable an account: there, it is deleted.
    $ways = $ad ? [
        'disabled' => [$set('userAccountControl', '514'), $set('userAccountControl', '512')],
        'expired' => [$set('accountExpires', $past), $set('accountExpires', '0')],
    ] : [
        'deleted' => [static fn (): bool => ldap_delete($boss, $dn('alice')), static fn () => $hire('alice', 'Alice-pass-1')],
    ];
    foreach ($ways as $how => [$close, $open]) {
        [, $alice] = $sign_in('alice', 'Alice-pass-1');
        assert_true($is_in($alice), 'in');
        assert_true($close(), "$how: " . ldap_error($boss));
        $age('alice', 1000);
        assert_eq(false, $is_in($alice), "$how: its session closes");
        assert_eq(false, $is_in($sign_in('alice', 'Alice-pass-1')[1]), "$how: it cannot sign in");
        $open();
    }
});

test('a password changed in the directory replaces the old one', function () use ($sign_in, $is_in, $age, $boss, $ad, $dn, $secret) {
    [, $alice] = $sign_in('alice', 'Alice-pass-1');
    assert_true(ldap_mod_replace($boss, $dn('alice'), $secret('Alice-pass-2')), ldap_error($boss));
    assert_true($is_in($sign_in('alice', 'Alice-pass-2')[1]), 'the new one opens');
    // OpenLDAP only dates passwords with a module this server does not load.
    if ($ad) {
        assert_eq(false, $is_in($alice), 'and what the old one had opened closes');
    }
    ldap_mod_replace($boss, $dn('alice'), $secret('Alice-pass-1'));
});

test('leaving the administrators takes the administration back', function () use ($sign_in, $is_in, $age, $group, $boss, $settings, $dn) {
    [, $bob] = $sign_in('bob', 'Bob-pass-1');
    // On Active Directory he belongs to the first group only through the second.
    @ldap_mod_add($boss, $settings['group'], ['member' => $dn('bob')]);
    ldap_mod_add($boss, $settings['admin_group'], ['member' => $dn('alice')]);
    ldap_mod_del($boss, $settings['admin_group'], ['member' => $dn('bob')]);
    $age('bob', 1000);
    assert_true($is_in($bob), 'still signed in');
    assert_eq(302, $bob->get('/admin.php')->status, 'but no longer an administrator');
    ldap_mod_add($boss, $settings['admin_group'], ['member' => $dn('bob')]);
    ldap_mod_del($boss, $settings['admin_group'], ['member' => $dn('alice')]);
});

test('a new name keeps the account; a name given to somebody else does not', function () use ($sign_in, $is_in, $row, $hire, $group, $boss, $ad, $dn) {
    $hire('erin', 'Erin-pass-1');
    $group('join', 'erin');
    $sign_in('erin', 'Erin-pass-1');
    $id = (int) $row('erin')['id'];
    ldap_rename($boss, $dn('erin'), $ad ? 'CN=erin2' : 'uid=erin2', '', true);
    if ($ad) {
        ldap_mod_replace($boss, $dn('erin2'), ['sAMAccountName' => 'erin2']);
    } else {
        ldap_mod_add($boss, getenv('STASHBIN_LDAP_GROUP'), ['member' => $dn('erin2')]);
    }
    assert_true($is_in($sign_in('erin2', 'Erin-pass-1')[1]), 'signs in under the new name');
    assert_eq($id, (int) $row('erin2')['id'], 'the same account');

    // Another account of the directory still has the name, here, of somebody new.
    db()->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['frank', $id]);
    $hire('frank', 'Frank-pass-1');
    $group('join', 'frank');
    assert_true($is_in($sign_in('frank', 'Frank-pass-1')[1]), 'the new one signs in');
    assert_true((int) $row('frank')['id'] !== $id, 'to an account of their own');
    assert_eq($id, (int) $row("frank~$id")['id'], 'the other one is kept aside');
});

group('When the directory does not answer');

test('our own accounts still sign in, the others are told why', function () use ($sign_in, $is_in, $user, $pass, $gone) {
    with_instance($gone, static function (string $base) use ($sign_in, $is_in, $user, $pass): void {
        assert_true($is_in($sign_in($user, $pass, at: $base)[1]), 'an account created here');
        [$answer, $browser] = $sign_in('alice', 'Alice-pass-1', at: $base);
        assert_eq([503, false], [$answer->status, $is_in($browser)], 'not signed in');
        assert_contains('L’annuaire de l’entreprise ne répond pas', $answer->body, 'and told so');
        assert_eq(503, $sign_in($user, 'wrong', at: $base)[0]->status, 'a wrong password for ours says the same');
    });
});

test('one visitor a minute waits for a directory that does not answer, not all', function () use ($sign_in, $is_in, $user, $pass) {
    // The system accepts the connection; nobody ever answers it.
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $port = substr((string) strrchr(stream_socket_get_name($silent, false), ':'), 1);
    with_instance(['STASHBIN_LDAP_URI' => "ldaps://127.0.0.1:$port"], static function (string $base) use ($sign_in, $user, $pass): void {
        $took = static function (callable $visit, int $status, string $what): float {
            $started = microtime(true);
            assert_eq($status, $visit()->status, $what);
            return microtime(true) - $started;
        };
        $try = static fn (): Response => $sign_in('alice', 'Alice-pass-1', at: $base)[0];
        $first = $took($try, 503, 'nobody answers');
        assert_true($first > 1 && $first < 4, sprintf('the first one waits, but not for long: %.1f s', $first));
        assert_true($took($try, 503, 'nor is asked again') < 1, 'the next one is told at once');
        [, $admin] = $sign_in($user, $pass, at: $base);
        assert_true($took(static fn (): Response => $admin->get('/admin.php'), 200, 'the status page') < 1, 'which does not wait either');
    });
    $set = static fn (int $ago) => milestone('directory_down', time() - $ago);
    $set(30);
    assert_eq(503, $sign_in('alice', 'Alice-pass-1')[0]->status, 'nobody asks within a minute');
    $set(61);
    assert_true($is_in($sign_in('alice', 'Alice-pass-1')[1]), 'then somebody does');
});

test('an incomplete entry is a matter for one person, not a breakdown', function () use ($sign_in, $is_in, $row, $age, $group, $ad, $boss, $dn) {
    if ($ad) {
        return; // Every account there has what we ask for.
    }
    foreach (['alice', 'bob'] as $who) {
        ldap_mod_replace($boss, $dn($who), ['employeeNumber' => "n-$who"]);
    }
    with_config("    'ldap' => null,", "    'ldap' => ['name' => 'employeeNumber'],", static function (string $base) use ($sign_in, $is_in, $boss, $dn, $group): void {
        $ask = static fn (string $name) => db()->prepare('UPDATE users SET verified = ? WHERE username = ?')->execute([time() - 1000, $name]);
        [, $alice] = $sign_in('alice', 'Alice-pass-1', at: $base);
        [, $bob] = $sign_in('bob', 'Bob-pass-1', at: $base);
        assert_eq([true, true], [$is_in($alice), $is_in($bob)], 'both in');
        ldap_mod_del($boss, $dn('alice'), ['employeeNumber' => []]);
        $ask('n-alice');
        assert_true($is_in($alice), 'her last answer holds');
        $group('leave', 'bob');
        $ask('n-bob');
        assert_eq(false, $is_in($bob), 'while his departure is noticed');
        $group('join', 'bob');
        assert_eq(200, $sign_in('alice', 'Alice-pass-1', at: $base)[0]->status, 'she is refused like anybody, not told of a breakdown');
        assert_true($is_in($sign_in('bob', 'Bob-pass-1', at: $base)[1]), 'and the others sign in');
    });
});

test('a breakdown is no time to guess the passwords of our own accounts', function () use ($user, $pass, $gone) {
    with_instance($gone, static function (string $base) use ($user): void {
        foreach ([$user, 'ghost'] as $name) {
            db()->exec('DELETE FROM login_attempts');
            $codes = array_map(static fn (): int => (new Http($base))->attemptLogin($name, 'no')->status, range(1, 11));
            assert_eq([...array_fill(0, 10, 503), 429], $codes, "$name: as many as on any other day");
        }
        assert_eq(503, (new Http($base))->attemptLogin('somebody else', 'no')->status, 'without closing the address to others');
    });
    db()->exec('DELETE FROM login_attempts');
});

test('a wrong current password is called wrong while the directory is down', function () use ($sign_in, $user, $pass, $gone) {
    with_instance($gone, static function (string $base) use ($sign_in, $user, $pass): void {
        [, $browser] = $sign_in($user, $pass, at: $base);
        $answer = $browser->submit('/account.php', ['current' => 'no', 'new' => 'long enough', 'again' => 'long enough']);
        assert_eq(200, $answer->status, 'no crash');
        assert_matches('/id="outcome"[^>]*>[^<]*mot de passe actuel/i', $answer->body, 'and said on the page');
    });
});

test('its last answer holds for a day, and no more', function () use ($sign_in, $row, $age, $gone) {
    $sign_in('alice', 'Alice-pass-1');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    with_instance($gone, static function (string $base) use ($token, $age): void {
        $try = static fn (): int => (new Http($base))->request('POST', '/api.php', '{}', [
            'Authorization' => "Bearer $token", 'Content-Type' => 'application/json',
        ])->status;
        $age('alice', 3600);
        assert_eq(400, $try(), 'an hour later');
        $age('alice', 90000);
        assert_eq([503, 503], [$try(), $try()], 'a day later, without calling it revoked');
    });
    $age('alice', 90000);
    assert_true(token_owner($token) !== null, 'nothing was lost once it answers again');
});

test('a mistake in the settings throws nobody out', function () use ($sign_in, $row, $age, $ad) {
    $sign_in('alice', 'Alice-pass-1');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    $mistakes = [
        'base' => ['STASHBIN_LDAP_BASE' => 'dc=elsewhere,dc=org'],
        'group' => ['STASHBIN_LDAP_GROUP' => 'cn=missing,dc=example,dc=org'],
        'not a group' => ['STASHBIN_LDAP_GROUP' => $ad ? 'CN=Users,DC=example,DC=org' : 'ou=groups,dc=example,dc=org'],
        'password' => ['STASHBIN_LDAP_BIND_PASS' => 'wrong'],
    ] + ($ad ? [] : [
        'a group of another domain' => ['STASHBIN_LDAP_GROUP' => 'cn=stashbin,ou=groups,dc=elsewhere,dc=org'],
        'members nobody may see' => ['STASHBIN_LDAP_BIND_DN' => 'cn=short-sighted,dc=example,dc=org', 'STASHBIN_LDAP_BIND_PASS' => 'Short-pass-1'],
        'an account that sees nobody' => ['STASHBIN_LDAP_BIND_DN' => 'cn=blind,dc=example,dc=org', 'STASHBIN_LDAP_BIND_PASS' => 'Blind-pass-1'],
    ]);
    foreach ($mistakes as $name => $env) {
        with_instance($env, static function (string $base) use ($token, $age, $name): void {
            $age('alice', 1000);
            $status = (new Http($base))->request('POST', '/api.php', '{}', [
                'Authorization' => "Bearer $token", 'Content-Type' => 'application/json',
            ])->status;
            assert_eq(400, $status, $name);
        });
        assert_eq(1, run_cli('directory.php', ['alice'], env: $env)[0], "$name: and the command says that something is wrong");
    }
    db()->exec("DELETE FROM milestones WHERE name = 'directory_down'");
    assert_true(token_owner($token) !== null, 'the token is still there');
});

test('an administrator stays one when their group is looked for in the wrong place', function () use ($sign_in, $row, $age, $ad) {
    if ($ad) {
        return; // Samba says that there is no such thing; other servers point elsewhere.
    }
    [, $bob] = $sign_in('bob', 'Bob-pass-1');
    with_instance(['STASHBIN_LDAP_ADMIN_GROUP' => 'cn=admins,dc=elsewhere,dc=org'], static function (string $base) use ($sign_in, $age, $row): void {
        $age('bob', 1000);
        $token = create_token((int) $row('bob')['id'], 'check', null);
        (new Http($base))->request('POST', '/api.php', '{}', ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json']);
        assert_eq(1, (int) $row('bob')['is_admin'], 'nothing was said about him');
    });
});

group('The connection');

test('passwords never travel in the clear, nor to a server nobody vouches for', function () {
    foreach ([
        ['STASHBIN_LDAP_URI' => 'ldap://directory'],
        ['STASHBIN_LDAP_URI' => 'ldaps://directory ldap://directory'],
        ['STASHBIN_LDAP_CA' => '/etc/ssl/certs/ca-certificates.crt'],
        ['STASHBIN_LDAP_CA' => '/nowhere.pem'],
    ] as $env) {
        [$code, $said] = run_cli('directory.php', ['alice'], env: $env);
        assert_eq(1, $code, json_encode($env) . " $said");
    }
    assert_eq(0, run_cli('directory.php', ['alice'], env: [
        'STASHBIN_LDAP_URI' => 'ldap://directory', 'STASHBIN_LDAP_STARTTLS' => '1',
    ])[0], 'STARTTLS is as good');
});

test('the command tells what the directory says', function () {
    [$code, $said] = run_cli('directory.php', ['bob']);
    assert_eq(0, $code, $said);
    assert_matches('/may sign in\s+yes\s+administrator\s+yes/', $said, 'bob');
    assert_eq(1, run_cli('directory.php', ['nobody'])[0], 'nobody');
});

test('the administration page reports on it, without its password', function () use ($sign_in, $user, $pass, $gone) {
    $page = $sign_in($user, $pass)[1]->get('/admin.php')->body;
    assert_contains('L’annuaire de l’entreprise répond.', $page, 'fine');
    assert_not_contains('Reader-pass-1', $page, 'no password');
    foreach ([[$gone, 'L’annuaire ne répond pas'], [['STASHBIN_LDAP_URI' => 'ldap://directory'], 'n’est pas chiffrée'], [['STASHBIN_LDAP_TYPE' => 'x'], 'est incomplet'],
        [['STASHBIN_LDAP_GROUP' => 'dc=example,dc=org'], 'ne montre aucun membre']] as [$env, $words]) {
        with_instance($env, static function (string $base) use ($sign_in, $user, $pass, $words): void {
            assert_contains($words, $sign_in($user, $pass, at: $base)[1]->get('/admin.php')->body, $words);
        });
    }
});

test('without the setting, its accounts open nothing', function () use ($sign_in, $is_in, $row) {
    [, $alice] = $sign_in('alice', 'Alice-pass-1');
    $token = create_token((int) $row('alice')['id'], 'backup', null);
    with_instance(['STASHBIN_LDAP_URI' => null], static function (string $base) use ($token, $sign_in, $is_in): void {
        assert_eq(false, $is_in($sign_in('alice', 'Alice-pass-1', at: $base)[1]), 'the password');
        assert_eq(401, (new Http($base))->request('POST', '/api.php', '{}', [
            'Authorization' => "Bearer $token", 'Content-Type' => 'application/json',
        ])->status, 'the token');
    });
});

require __DIR__ . '/directory/corners.php';

exit(summary($ad ? 'Directory (Active Directory)' : 'Directory (LDAP)'));
