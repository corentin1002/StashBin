<?php
// src/health.php
declare(strict_types=1);

group('Health — health_checks()');

$healthy = [
    'now' => 1_000_000, 'https' => true, 'forwarded_proto' => '', 'host' => 'stash.example', 'remote' => '203.0.113.7',
    'forwarded_for' => null, 'trust_proxy' => false,
    'document_root' => '/srv/stashbin/public', 'project_root' => '/srv/stashbin',
    'database' => 'ok', 'post_max' => 8 * 1024 ** 2, 'max_size' => 2 * 1024 ** 2, 'largest' => 2 * 1024 ** 2, 'memory' => 128 * 1024 ** 2,
    'room' => ['disk' => 1024 ** 4, 'reusable' => 0], 'misunderstood' => [], 'clock_doubt' => null,
    'cron' => 1_000_000 - 900, 'mail_from' => '', 'mail_function' => true, 'mailer' => false,
    'public_url' => null, 'directory' => 'off', 'sso' => 'off', 'rules' => 'none',
];
$verdict = static fn (string $check, array $facts): array => array_values(health_checks($facts + $healthy)[$check]);

test('a sound installation is reported as such', function () use ($healthy) {
    foreach (health_checks($healthy) as $name => $check) {
        assert_eq('ok', $check['level'], $name);
    }
});

test('plain HTTP is critical, except on the machine itself', function () use ($verdict) {
    assert_eq(['critical', 'https_missing'], $verdict('https', ['https' => false]), 'ordinary host name');
    foreach (['localhost', 'localhost:8080', '127.0.0.1:80', '[::1]:8080'] as $host) {
        assert_eq(['ok', 'https_ok'], $verdict('https', ['https' => false, 'host' => $host]), $host);
    }
    assert_eq(['critical', 'https_unannounced'], $verdict('https', ['https' => false, 'trust_proxy' => true]), 'a proxy that does not say');
    assert_eq(['critical', 'https_missing'], $verdict('https', ['https' => false, 'trust_proxy' => true, 'forwarded_proto' => 'http']), 'or says there is none');
    assert_eq('critical', $verdict('https', ['https' => false, 'host' => 'localhost.example'])[0], 'a name that only starts like it');
});

test('a document root above public/ is a problem', function () use ($verdict) {
    assert_eq('error', $verdict('root', ['document_root' => '/srv/stashbin'])[0], 'the project itself');
    assert_eq('error', $verdict('root', ['document_root' => '/srv'])[0], 'a parent');
    assert_eq('error', $verdict('root', ['document_root' => '/'])[0], 'everything');
    assert_eq('ok', $verdict('root', ['document_root' => '/srv/stash'])[0], 'a sibling with a similar name');
});

test('a proxy is reported when undeclared, or declared and absent', function () use ($verdict) {
    assert_eq(['warn', 'proxy_undeclared'], $verdict('proxy', ['forwarded_for' => '198.51.100.4']), 'undeclared');
    assert_eq('ok', $verdict('proxy', ['forwarded_for' => '1.2.3.4, 203.0.113.7'])[0], 'one that restores the address itself');
    assert_eq(['error', 'proxy_absent'], $verdict('proxy', ['trust_proxy' => true]), 'declared, absent');
    $declared = static fn (string $addresses): array => $verdict('proxy', ['trust_proxy' => true, 'forwarded_for' => $addresses]);
    assert_eq(['ok', 'proxy_trusted', ['address' => '198.51.100.4']], $declared('198.51.100.4'), 'both, with the address read');
    assert_eq(['error', 'proxy_several', ['address' => '192.0.2.10']], $declared('198.51.100.4, 192.0.2.10'), 'a second proxy, taken for the visitor');
    assert_eq('ok', $declared('198.51.100.4, 198.51.100.4')[0], 'a second proxy, told about the first');
});

test('an address that cannot be used is a problem', function () use ($verdict) {
    assert_eq(['ok', 'address_ok', ['address' => 'https://example.org/']], $verdict('address', ['public_url' => 'https://example.org/']), 'set');
    assert_eq(['error', 'address_invalid'], $verdict('address', ['public_url' => false]), 'ignored');
});

test('a database that cannot be written, or is out of date, is a problem', function () use ($verdict) {
    assert_eq(['error', 'database_readonly'], $verdict('database', ['database' => 'readonly']), 'read only');
    assert_eq(['error', 'database_full'], $verdict('database', ['database' => 'full']), 'not a question of ownership');
});

test('a php.ini limit below max_size is pointed out', function () use ($verdict) {
    assert_eq(['warn', 'size_capped'], $verdict('size', ['post_max' => 1024 ** 2]), 'below');
    assert_eq('ok', $verdict('size', ['post_max' => 0])[0], '0 means no limit');
    assert_eq(['error', 'size_memory'], $verdict('size', ['memory' => 9 * 1024 ** 2]), 'nor can PHP hold it');
    assert_eq('ok', $verdict('size', ['memory' => -1])[0], '-1 means no limit either');
    assert_eq([8 * 1024 ** 2, 2 * 1024 ** 3, 512, 0], array_map('ini_bytes', ['8M', '2g', '512', '0']), 'shorthand read');
});

test('a cron job never set up is advice, one that stopped is a problem', function () use ($verdict) {
    assert_eq(['warn', 'cron_never'], $verdict('cron', ['cron' => null]), 'never');
    assert_eq('ok', $verdict('cron', ['cron' => 1_000_000 - 25 * 3600])[0], 'once a night is enough');
    assert_eq(['error', 'cron_ahead'], $verdict('cron', ['cron' => 1_000_000 + 30 * 86400]), 'a date to come says nothing');
    assert_eq(['error', 'cron_stopped'], $verdict('cron', ['cron' => 1_000_000 - 27 * 3600]), 'stopped');
});

test('a disk that fills up is announced, and closes creation while there is still room for the rest', function () use ($verdict) {
    $mb = 1024 ** 2;
    $with = static fn (int $disk, int $reusable = 0): array => $verdict('space', ['room' => ['disk' => $disk * $mb, 'reusable' => $reusable * $mb]]);
    assert_eq(['ok', 'space_ok', ['free' => '1 GiB']], $with(1024), 'plenty');
    assert_eq('warn', $with(30)[0], 'low');
    assert_eq(['error', 'space_full'], array_slice($with(5), 0, 2), 'too low');
    assert_eq('warn', $with(5, 4)[0], 'what the file holds and will use again counts');
    assert_eq('error', $with(3, 1000)[0], 'but erasing needs some on the disk itself');
    assert_eq(['ok', 'space_unknown'], $verdict('space', ['room' => null]), 'a database server');
});

test('a clock that jumped is reported, and so is a setting nobody can read', function () use ($verdict) {
    assert_eq(['warn', 'clock_jumped'], $verdict('clock', ['clock_doubt' => 999_000]), 'the clock');
    assert_eq(['error', 'settings_wrong', ['names' => 'max_size']], $verdict('settings', ['misunderstood' => ['max_size']]), 'the setting, by name');
});

test('every verdict has its text', function () {
    preg_match_all("/'(?:ok|warn|error|critical)', '(\w+_\w*[a-z])'/", (string) file_get_contents(ROOT . '/src/health.php'), $m);
    assert_true(count($m[1]) > 10, 'verdicts found in the code');
    foreach ($m[1] as $message) {
        assert_true(isset(load_lang('fr')["health.$message"]), "health.$message");
    }
});

test('a milestone remembers the last time only', function () {
    assert_eq(null, last_milestone('test'), 'nothing yet');
    milestone('test');
    milestone('test');
    assert_true(abs(time() - (int) last_milestone('test')) <= 2, 'now');
    db()->exec("DELETE FROM milestones WHERE name = 'test'");
});

test('sizes are readable', function () {
    assert_eq(['512 B', '48 KiB', '1.5 MiB', '3 GiB'], array_map('human_bytes', [512, 49152, 1572864, 3 * 1024 ** 3]), 'units');
});

test('the crontab line runs the purge of this very installation', function () {
    assert_matches('#^\*/15 \* \* \* \* \S*php \'' . preg_quote(ROOT) . '/bin/purge\.php\' >/dev/null$#', cron_line(), 'line');
});

test('sending emails is optional, but a setting that cannot work is a problem', function () use ($verdict) {
    assert_eq(['ok', 'mail_off'], $verdict('mail', []), 'not configured');
    assert_eq(['ok', 'mail_ok'], $verdict('mail', ['mail_from' => 'a@example.org', 'mailer' => true]), 'configured');
    assert_eq(['error', 'mail_bad_sender'], $verdict('mail', ['mail_from' => 'nobody', 'mailer' => true]), 'not an address');
    assert_eq(['error', 'mail_disabled'], $verdict('mail', ['mail_from' => 'a@example.org', 'mail_function' => false]), 'mail() disabled');
    assert_eq(['error', 'mail_no_program'], $verdict('mail', ['mail_from' => 'a@example.org']), 'nothing to send with');
});

test('the overall verdict is the worst of them all', function () {
    $levels = static fn (string ...$l): array => array_map(static fn ($x) => ['level' => $x, 'message' => ''], $l);
    assert_eq('ok', worst_level($levels('ok', 'ok')), 'all is well');
    assert_eq('warn', worst_level($levels('ok', 'warn')), 'one piece of advice');
    assert_eq('error', worst_level($levels('error', 'warn', 'ok')), 'one problem');
});

test('what the checks look at is really measured', function () {
    $checks = static function (string $root): array {
        $_SERVER['DOCUMENT_ROOT'] = $root;
        $checks = health_checks(health_facts());
        unset($_SERVER['DOCUMENT_ROOT']);
        return array_map(static fn (array $c): string => $c['level'], $checks);
    };
    assert_eq('ok', $checks(ROOT . '/public')['root'], 'public/ served');
    assert_eq('error', $checks(ROOT)['root'], 'the whole project served');
    assert_eq('ok', $checks(ROOT . '/public')['database'], 'writable');
    db()->exec('PRAGMA query_only = ON');
    $level = $checks(ROOT . '/public')['database'];
    db()->exec('PRAGMA query_only = OFF');
    assert_eq('error', $level, 'read-only');
});

test('the settings on display leave out the database', function () use ($dbPath) {
    $shown = visible_settings();
    assert_true(!array_key_exists('db', $shown), 'not among them');
    assert_not_contains(basename($dbPath), json_encode($shown), 'nor inside another');
});

test('rules that apply are said to, and one that makes no sense is a problem', function () use ($verdict) {
    assert_eq(['ok', 'rules_ok'], $verdict('rules', ['rules' => 'ok']), 'applied');
    assert_eq(['error', 'rules_invalid'], $verdict('rules', ['rules' => 'invalid']), 'not understood');
    assert_eq('ok', rules_state(['max_reads' => 1] + config()), 'one is enough');
});

test('what cannot wait is listed first', function () {
    $levels = by_severity(['a' => ['level' => 'warn'], 'b' => ['level' => 'critical'], 'c' => ['level' => 'warn'], 'd' => ['level' => 'error']]);
    assert_eq(['b', 'd', 'a', 'c'], array_keys($levels), 'and the rest stays in order');
});
