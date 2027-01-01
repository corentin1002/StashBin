<?php
// src/credentials.php, and the names src/accounts.php accepts.
declare(strict_types=1);

group('Names and passwords — valid_username() / password_problem()');

test('a password is neither too short nor longer than bcrypt reads', function () {
    assert_eq('password_short', password_problem('1234567'), '7 characters');
    assert_eq(null, password_problem('12345678'), '8 characters');
    assert_eq(null, password_problem(str_repeat('a', 72)), '72 bytes');
    assert_eq('password_long', password_problem(str_repeat('a', 73)), '73 bytes');
    assert_eq('password_long', password_problem("abcdefgh\0ijk"), 'a null byte ends it for bcrypt');
});

test('everything drawn at random comes from the generator of the system', function () {
    // The others can be worked out from a few of their results: nothing would
    // look wrong, and every key and token would be there for the guessing.
    $weak = [
        'php' => '/\b(mt_rand|rand|mt_srand|srand|uniqid|lcg_value|str_shuffle|shuffle|array_rand)\s*\(/',
        'js'  => '/Math\s*\.\s*random/',
        'py'  => '/^\s*(import|from)\s+random\b|\brandom\.\w+\(/m',
        'ps1' => '/Get-Random\b|System\.Random\b/',
    ];
    $checked = 0;
    foreach (['bin', 'clients', 'public', 'src'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ROOT . "/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
            $pattern = $weak[$file->getExtension()] ?? null;
            if ($pattern !== null) {
                assert_eq(0, preg_match($pattern, (string) file_get_contents((string) $file), $m), "$folder/{$file->getFilename()}: " . ($m[0] ?? ''));
                $checked++;
            }
        }
    }
    assert_true($checked > 60, "files were actually read: $checked");
});

test('a name that could not be typed again is refused', function () {
    foreach (['alice', 'Zoé Dupont', 'a@b.example'] as $name) {
        assert_true(valid_username($name), $name);
    }
    foreach (['', ' alice', "ali\nce", str_repeat('a', 191), "\xff", 'svc:ci', "alice\n"] as $name) {
        assert_true(!valid_username($name), json_encode($name, JSON_INVALID_UTF8_SUBSTITUTE));
    }
});

// ---------------------------------------------------------------------------
group('Failed sign-ins — login_buckets()');

test('an IPv6 client is counted by its network, not its address', function () {
    // A single machine owns a whole /64 and can use a new address every time.
    $address = static fn (string $ip): string => array_keys(login_buckets('alice', $ip))[0];
    assert_eq($address('2001:db8:1:2::1'), $address('2001:db8:1:2:ffff::9'), 'same network, same count');
    assert_true($address('2001:db8:1:2::1') !== $address('2001:db8:1:3::1'), 'another network, another count');
    assert_true($address('192.0.2.1') !== $address('192.0.2.2'), 'IPv4 addresses are told apart');
    assert_true($address('::ffff:192.0.2.1') !== $address('::ffff:192.0.2.2'), 'even written the IPv6 way');
    assert_eq($address('192.0.2.1'), $address('::ffff:192.0.2.1'), 'and both ways are one address');
});

// ---------------------------------------------------------------------------
group('Credentials — verify_credentials()');

$account = static function (string $name, string $hash): void {
    db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')->execute([$name, $hash, time()]);
};

test('opens the right account with the right password, and nothing else', function () use ($account) {
    $account('cred-alice', password_hash('correct horse', PASSWORD_DEFAULT));
    assert_eq('cred-alice', verify_credentials('cred-alice', 'correct horse')['username'] ?? null, 'right pair accepted');
    assert_eq(null, verify_credentials('cred-alice', 'wrong'), 'wrong password');
    assert_eq(null, verify_credentials('cred-nobody', 'correct horse'), 'unknown account');
});

test('an unknown account, or one awaiting its invitation, takes as long to refuse as a wrong password', function () use ($account) {
    // The message was already the same; the clock was what told them apart.
    $account('cred-timing', password_hash('correct horse', PASSWORD_DEFAULT));
    // Processor time rather than the clock, which a busy machine stretches.
    $spent = static function (): float {
        $usage = getrusage();
        return $usage['ru_utime.tv_sec'] * 1e3 + $usage['ru_utime.tv_usec'] / 1e3;
    };
    $fastest = static function (string $name) use ($spent): float {
        $best = INF;
        for ($i = 0; $i < 3; $i++) {
            $start = $spent();
            verify_credentials($name, 'wrong');
            $best = min($best, $spent() - $start);
        }
        return $best;
    };
    $known = $fastest('cred-timing');
    $account('cred-timing-invited', '');
    foreach (['cred-timing-unknown', 'cred-timing-invited'] as $name) {
        $ratio = $fastest($name) / $known;
        assert_true($ratio > 0.5 && $ratio < 2, sprintf('%s: comparable durations (ratio %.2f)', $name, $ratio));
    }
});

test('an account hashed at an older cost is brought up to date as it signs in', function () use ($account) {
    // PHP 8.4 went from 10 to 12: a cheaper hash answers faster than the
    // default one, and that difference names the account.
    $account('cred-old', password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 5]));
    $stored = static fn (): string => db()->query("SELECT pass_hash FROM users WHERE username = 'cred-old'")->fetchColumn();
    $before = $stored();
    verify_credentials('cred-old', 'wrong');
    assert_eq($before, $stored(), 'a wrong password changes nothing');
    assert_true(verify_credentials('cred-old', 'correct horse') !== null, 'the old hash still opens the account');
    assert_true(!password_needs_rehash($stored(), PASSWORD_DEFAULT), 'and has been replaced');
    assert_true(verify_credentials('cred-old', 'correct horse') !== null, 'by one that opens it too');
});

test('signing in with the old password while it is being changed does not bring it back', function () use ($account) {
    // The new hash takes a while to compute: the change lands in the middle.
    $account('cred-race', password_hash('the old password', PASSWORD_BCRYPT, ['cost' => 5]));
    $id = (int) db()->query("SELECT id FROM users WHERE username = 'cred-race'")->fetchColumn();
    $process = proc_open(
        [PHP_BINARY, '-r', 'require $argv[1]; db(); echo "go"; flush();'
            . 'verify_credentials("cred-race", "the old password");', '--', ROOT . '/src/bootstrap.php'],
        [1 => ['pipe', 'w']],
        $pipes
    );
    $new = password_hash('the new password', PASSWORD_DEFAULT);
    fread($pipes[1], 2);
    usleep(15_000);
    db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([$new, $id]);
    assert_eq(0, proc_close($process), 'no crash');
    // Whether that sign-in got through first does not matter; what is left does.
    assert_eq(null, verify_credentials('cred-race', 'the old password'), 'the old password no longer opens anything');
    assert_true(verify_credentials('cred-race', 'the new password') !== null, 'the new one does');
});

test('an invitation lasts as long as configured', function () use ($account) {
    $account('cred-invited', '');
    $id = (int) db()->query("SELECT id FROM users WHERE username = 'cred-invited'")->fetchColumn();
    issue_invitation($id);
    $expires = (int) db()->query("SELECT invite_expires FROM users WHERE id = $id")->fetchColumn();
    assert_true(abs($expires - time() - 72 * 3600) < 5, '72 hours by default');
});
