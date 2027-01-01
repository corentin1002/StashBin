<?php
// What real directories hold, and what happens at the worst moment.
declare(strict_types=1);

group('Corner cases — people');

// Puts an entry in the directory and in the group, under any name.
$add = static function (string $rdn, string $login, string $password, string $under = '') use ($boss, $ad, $settings, $secret): string {
    $parent = $under !== '' ? $under : ($ad ? 'CN=Users,DC=example,DC=org' : 'ou=people,dc=example,dc=org');
    $where = ($ad ? 'CN=' : 'cn=') . ldap_escape($rdn, '', LDAP_ESCAPE_DN) . ",$parent";
    $entry = $ad
        ? ['objectClass' => 'user', 'sAMAccountName' => $login, 'userAccountControl' => '512']
        : ['objectClass' => 'inetOrgPerson', 'uid' => $login, 'cn' => $rdn, 'sn' => 'x'];
    assert_true(ldap_add($boss, $where, $entry + $secret($password)), "$rdn: " . ldap_error($boss));
    // 20: LDAP leaves in its groups the people it no longer has.
    assert_true(@ldap_mod_add($boss, $settings['group'], ['member' => $where]) || ldap_errno($boss) === 20, "$rdn, group: " . ldap_error($boss));
    return $where;
};
$unit = static function (string $name) use ($boss): string {
    ldap_add($boss, "ou=$name,dc=example,dc=org", ['objectClass' => 'organizationalUnit', 'ou' => $name]);
    return "ou=$name,dc=example,dc=org";
};
$inside = static fn (string $name, string $password): bool => $is_in($sign_in($name, $password)[1]);

test('names and entries hold commas, brackets, accents and apostrophes', function () use ($add, $inside, $row) {
    foreach ([
        ['Dupont, Jean (IT) *', 'jean.dupont'],
        ['Back\\slash #1 + "quotes"', "o'neil"],
        ['Hélène Müller', 'hélène'],
        ['Two Words', 'two words'],
    ] as [$rdn, $login]) {
        $add($rdn, $login, 'Corner-pass-1');
        assert_true($inside($login, 'Corner-pass-1'), "$rdn / $login");
        assert_true($row($login) !== false, "$login: under its own name");
    }
});

test('a password may be long, accented, and hold colons and spaces', function () use ($add, $inside, $base) {
    $password = ' Pâss: wörd ' . str_repeat('x9', 40) . ' ';
    $add('Long', 'longpass', $password);
    assert_true($inside('longpass', $password), 'from the form');
    assert_eq(false, $inside('longpass', substr($password, 0, 72)), 'nothing is cut at 72 bytes');
    assert_eq(false, $inside('longpass', trim($password)), 'nor trimmed');
    assert_eq(400, (new Http($base))->request('POST', '/api.php', '{}', [
        'Authorization' => 'Basic ' . base64_encode("longpass:$password"), 'Content-Type' => 'application/json',
    ])->status, 'from a program');
});

test('a name two people answer to opens neither account', function () use ($add, $inside, $unit, $ad, $boss) {
    $add('Twin one', 'twin', 'Corner-pass-1', $unit('north'));
    if ($ad) {
        // Active Directory does not let one login be the other login of somebody else.
        $second = $add('Twin two', 'twin2', 'Corner-pass-2', $unit('south'));
        assert_eq(false, @ldap_mod_replace($boss, $second, ['userPrincipalName' => 'twin']), 'refused by the directory');
    } else {
        $second = $add('Twin two', 'twin', 'Corner-pass-2', $unit('south'));
        assert_eq([false, false], [$inside('twin', 'Corner-pass-1'), $inside('twin', 'Corner-pass-2')], 'neither');
        ldap_delete($boss, $second);
    }
    assert_true($inside('twin', 'Corner-pass-1'), 'alone');
});

test('somebody moved to another department keeps their account and session', function () use ($add, $sign_in, $is_in, $row, $age, $unit, $boss, $ad, $settings) {
    $from = $add('Mover', 'mover', 'Corner-pass-1');
    [, $browser] = $sign_in('mover', 'Corner-pass-1');
    $id = (int) $row('mover')['id'];
    $to = $unit('moved');
    assert_true(ldap_rename($boss, $from, 'cn=Mover', $to, true), ldap_error($boss));
    if (!$ad) {
        ldap_mod_add($boss, $settings['group'], ['member' => "cn=Mover,$to"]);
    }
    $age('mover', 1000);
    assert_true($is_in($browser), 'still in');
    assert_eq($id, (int) $row('mover')['id'], 'the same account');
});

test('somebody deleted and created again starts from nothing', function () use ($add, $inside, $row, $boss) {
    $where = $add('Again', 'again', 'Corner-pass-1');
    $inside('again', 'Corner-pass-1');
    $id = (int) $row('again')['id'];
    ldap_delete($boss, $where);
    $add('Again', 'again', 'Corner-pass-1');
    assert_true($inside('again', 'Corner-pass-1'), 'signs in');
    assert_true((int) $row('again')['id'] !== $id, 'to another account');
    assert_eq($id, (int) $row("again~$id")['id'], 'the first one is kept aside');
});

test('the longest name there can be is set aside too', function () use ($row) {
    $name = str_repeat('é', 95);
    $person = ['source' => 'ldap', 'name' => $name, 'stamp' => '1', 'member' => true, 'admin' => false];
    $id = (int) directory_account($person + ['id' => 'aa01'])['id'];
    assert_true(directory_account($person + ['id' => 'aa02']) !== null, 'the newcomer gets it');
    assert_true(valid_username((string) account_name($id)), 'the first one still has a name that can be listed');
    assert_true((int) $row($name)['id'] !== $id, 'and it is another');
});

test('a name we could not list is refused, and does not pass for a breakdown', function () use ($add, $sign_in, $ad, $boss) {
    if ($ad) {
        // Active Directory refuses such a name itself.
        $odd = @ldap_add($boss, 'CN=Odd,CN=Users,DC=example,DC=org', ['objectClass' => 'user', 'sAMAccountName' => 'odd:name']);
        assert_eq(false, $odd, 'refused by the directory');
        return;
    }
    $where = $add('Odd', 'odd', 'Corner-pass-1');
    ldap_mod_replace($boss, $where, ['uid' => ['odd:name', 'odd']]);
    assert_eq(200, $sign_in('odd', 'Corner-pass-1')[0]->status, 'an ordinary refusal');
});

test('a password that has to be changed first is refused, and does not pass for a breakdown', function () use ($add, $sign_in, $is_in, $ad, $boss) {
    $where = $add('Fresh', 'fresh', 'Corner-pass-1');
    // On LDAP, an entry that has no password at all is the nearest thing.
    assert_true($ad ? ldap_mod_replace($boss, $where, ['pwdLastSet' => '0']) : ldap_mod_del($boss, $where, ['userPassword' => []]), ldap_error($boss));
    [$answer, $browser] = $sign_in('fresh', 'Corner-pass-1');
    assert_eq([200, false], [$answer->status, $is_in($browser)], 'an ordinary refusal');
});

test('groups that contain each other do not go round for ever', function () use ($inside, $boss, $ad, $settings) {
    if ($ad) {
        assert_true(ldap_mod_add($boss, $settings['admin_group'], ['member' => $settings['group']]), ldap_error($boss));
    }
    assert_true($inside('alice', 'Alice-pass-1'), 'signed in');
    if ($ad) {
        ldap_mod_del($boss, $settings['admin_group'], ['member' => $settings['group']]);
    }
});

group('Corner cases — time and crowds');

test('four first sign-ins at once open one account', function () use ($add, $row) {
    $add('Crowd', 'crowd', 'Corner-pass-1');
    db()->exec('DELETE FROM login_attempts');
    $said = at_once('$_SERVER["REMOTE_ADDR"] = "198.51.100." . $argv[3];
        $user = directory_sign_in("crowd", "Corner-pass-1", false); echo $user ? $user["id"] : json_encode($user);',
        array_map(static fn (int $i): array => [$i], range(1, 4)));
    assert_eq(1, count(array_unique($said)), 'the same for all: ' . implode(', ', $said));
    assert_eq((string) $row('crowd')['id'], $said[0], 'and it is that one');
    // Without the directory in between, they collide for good: some engines then
    // sacrifice one of them, which has to start again.
    foreach (range(1, 15) as $round) {
        $said = at_once('echo directory_account(["source" => "ldap", "id" => $argv[3], "name" => $argv[3], "stamp" => "", "admin" => false])["id"];',
            array_fill(0, 12, ["rush-$round"]));
        assert_eq(1, count(array_unique($said)), "one account, round $round");
    }
    db()->exec("DELETE FROM users WHERE username LIKE 'rush-%'");
});

test('twenty requests of one session at the moment of the check all go through', function () use ($sign_in, $row, $age) {
    $sign_in('alice', 'Alice-pass-1');
    $token = create_token((int) $row('alice')['id'], 'crowd', null);
    $age('alice', 1000);
    $said = at_once('echo token_owner($argv[3]) === null ? "out" : "in";', array_fill(0, 20, [$token]));
    assert_eq(['in'], array_values(array_unique($said)), 'nobody is turned away');
});

test('guesses sent together do not get past the limit', function () use ($add) {
    $add('Target', 'target', 'Corner-pass-1');
    db()->exec('DELETE FROM login_attempts');
    $said = at_once('echo is_int(directory_sign_in("target", "guess", false)) ? "refused" : "asked";', array_fill(0, 12, []));
    $asked = array_count_values($said)['asked'] ?? 0;
    assert_true($asked <= 4, "at most four reach the directory, not $asked");
    db()->exec('DELETE FROM login_attempts');
});

test('a clock set back does not put the next check off', function () use ($sign_in, $is_in, $age, $group) {
    [, $alice] = $sign_in('alice', 'Alice-pass-1');
    $group('leave', 'alice');
    $age('alice', -100000);
    assert_eq(false, $is_in($alice), 'an answer from the future is no answer');
    $group('join', 'alice');
    [, $alice] = $sign_in('alice', 'Alice-pass-1');
    $group('leave', 'alice');
    $age('alice', 1000);
    db()->prepare("INSERT INTO milestones (name, at) VALUES ('directory_down', ?)")->execute([time() + 100000]);
    assert_eq(false, $is_in($alice), 'nor is a breakdown from the future');
    $group('join', 'alice');
});

group('Corner cases — the server');

test('a server that takes the call and says nothing is given up on', function () {
    // The system accepts the connection; nobody ever answers it.
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    $port = substr((string) strrchr(stream_socket_get_name($silent, false), ':'), 1);
    foreach ([["ldaps://127.0.0.1:$port", null], ["ldap://127.0.0.1:$port", '1']] as [$uri, $starttls]) {
        $started = microtime(true);
        $process = proc_open(
            ['timeout', '20', PHP_BINARY, ROOT . '/bin/directory.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            array_filter(['STASHBIN_LDAP_URI' => $uri, 'STASHBIN_LDAP_STARTTLS' => $starttls] + getenv(), static fn ($v) => $v !== null)
        );
        $code = proc_close($process);
        $took = microtime(true) - $started;
        assert_true($code === 1 && $took < 12, sprintf('%s: exit code %d after %.1f s', substr($uri, 0, 5), $code, $took));
    }
});

test('the second server takes over from the first', function () {
    [$code, $said] = run_cli('directory.php', ['alice'], env: ['STASHBIN_LDAP_URI' => 'ldaps://127.0.0.1:1 ldaps://directory']);
    assert_eq(0, $code, $said);
});

test('a server that is switched off is waited for once a minute, not at each connection', function () use ($sign_in, $is_in) {
    // Nobody has this address, and nothing says so.
    with_instance(['STASHBIN_LDAP_URI' => 'ldaps://192.0.2.1 ldaps://directory'], static function (string $at) use ($sign_in, $is_in): void {
        $took = static function () use ($sign_in, $is_in, $at): float {
            $started = microtime(true);
            assert_true($is_in($sign_in('alice', 'Alice-pass-1', at: $at)[1]), 'the other one answers');
            return microtime(true) - $started;
        };
        $first = $took();
        assert_true($first < 3.5, sprintf('once for the two connections it takes: %.1f s', $first));
        assert_true($took() < 1, 'then not at all');
        db()->exec("UPDATE milestones SET at = at - 61 WHERE name LIKE 'server:%'");
        assert_true($took() > 1, 'and it is given another chance after a minute');
    });
    db()->exec("DELETE FROM milestones WHERE name LIKE 'server:%'");
});

test('a server under another name than its certificate is refused', function () {
    $address = gethostbyname('directory');
    [$code, $said] = run_cli('directory.php', [], env: ['STASHBIN_LDAP_URI' => "ldaps://$address"]);
    assert_eq(1, $code, "$address: $said");
});

test('the sign-in page says which password it wants', function () {
    assert_contains('ceux de l’entreprise', (new Http(getenv('STASHBIN_URL')))->get('/login.php')->body, 'the one of the company');
});
