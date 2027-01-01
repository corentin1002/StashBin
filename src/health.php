<?php
// The checks shown on the administration page.
declare(strict_types=1);

// Everything the checks below look at, gathered in one place so that they can
// be given anything else in a test.
function health_facts(): array
{
    try {
        milestone('health');
        $database = 'ok';
    } catch (PDOException $e) {
        $database = is_storage_full($e) ? 'full' : 'readonly';
    }
    $root = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    return [
        'now'           => time(),
        'https'         => request_is_https(),
        'forwarded_proto' => trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')),
        'host'          => (string) ($_SERVER['HTTP_HOST'] ?? ''),
        'remote'        => $_SERVER['REMOTE_ADDR'] ?? null,
        'forwarded_for' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        'trust_proxy'   => trust_proxy(),
        'public_url'    => public_url(config()),
        'document_root' => $root === '' ? '' : (string) realpath($root),
        'project_root'  => (string) realpath(dirname(__DIR__)),
        'database'      => $database,
        'room'          => storage_room(),
        'largest'       => max_size(),
        'memory'        => ini_bytes((string) ini_get('memory_limit')),
        'post_max'      => ini_bytes((string) ini_get('post_max_size')),
        'max_size'      => config()['max_size'],
        'misunderstood' => config()['misunderstood'],
        'clock_doubt'   => last_milestone('clock_doubt'),
        'cron'          => last_milestone('purge_cron'),
        'mail_from'     => trim((string) (config()['mail_from'] ?? '')),
        'mail_function' => function_exists('mail'),
        'mailer'        => mailer_present(),
        'directory'     => directory_state(),
        'sso'           => sso_state(),
        'rules'         => rules_state(config()),
    ];
}

function rules_state(array $config): string
{
    try {
        $rules = creation_rules($config);
    } catch (InvalidArgumentException $e) {
        error_log('StashBin: ' . $e->getMessage());
        return 'invalid';
    }
    return [$rules['longest'], $rules['reads']] === [null, null] ? 'none' : 'ok';
}

// Judges each aspect of the installation: "ok", "warn" (it works, but),
// "error" (a promise is not kept) or "critical" (nothing works, or not safely).
// "message" names what to say about it, under "health." in the dictionaries.
//
// @return array<string,array{level:string,message:string,vars?:array<string,string>}>
function health_checks(array $f): array
{
    $verdict = static fn (string $level, string $message): array => ['level' => $level, 'message' => $message];

    // Browsers offer cryptography over HTTPS and on the machine itself, nowhere
    // else: over plain HTTP nothing can be created or read.
    if ($f['https'] || is_loopback($f['host'])) {
        $https = $verdict('ok', 'https_ok');
    } else {
        $https = $f['trust_proxy'] && $f['forwarded_proto'] === ''
            ? $verdict('critical', 'https_unannounced')
            : $verdict('critical', 'https_missing');
    }

    // A proxy that is there and not declared makes every visitor share one
    // address, in the access log and in the count of failed sign-ins. One that
    // is declared and not there lets each visitor choose theirs.
    $hops = array_map('trim', explode(',', (string) $f['forwarded_for']));
    $last = end($hops);
    if ($f['trust_proxy'] && $last === '') {
        $proxy = $verdict('error', 'proxy_absent');
    } elseif ($f['trust_proxy']) {
        // The last address is the one believed. When another proxy comes first, it
        // is that proxy's, for everybody: an administrator forges no header.
        $proxy = $verdict(...($hops[0] === $last ? ['ok', 'proxy_trusted'] : ['error', 'proxy_several']))
            + ['vars' => ['address' => (string) pick_client_ip($f['remote'], $f['forwarded_for'], true)]];
    } else {
        $proxy = $last !== '' && $last !== $f['remote']
            ? $verdict('warn', 'proxy_undeclared')
            : $verdict('ok', 'proxy_none');
    }

    $exposed = $f['document_root'] !== ''
        && str_starts_with($f['project_root'] . '/', rtrim($f['document_root'], '/') . '/');

    if ($f['cron'] === null) {
        $cron = $verdict('warn', 'cron_never');
    } elseif ($f['cron'] > $f['now'] + 300) {
        // Left by a clock that ran ahead: it would say "fine" until that day.
        $cron = $verdict('error', 'cron_ahead');
    } else {
        // Over a day rather than over the interval suggested: an operator is
        // free to run it once a night.
        $cron = $f['now'] - $f['cron'] > 26 * 3600 ? $verdict('error', 'cron_stopped') : $verdict('ok', 'cron_ok');
    }

    if ($f['mail_from'] === '') {
        $mail = $verdict('ok', 'mail_off');
    } elseif (!valid_email($f['mail_from'])) {
        $mail = $verdict('error', 'mail_bad_sender');
    } elseif (!$f['mail_function']) {
        $mail = $verdict('error', 'mail_disabled');
    } else {
        $mail = $f['mailer'] ? $verdict('ok', 'mail_ok') : $verdict('error', 'mail_no_program');
    }

    if ($f['room'] === null) {
        $space = $verdict('ok', 'space_unknown');
    } else {
        $space = match (true) {
            !enough_room($f['room'], $f['largest']) => $verdict('error', 'space_full'),
            $f['room']['disk'] < 20 * $f['largest'] => $verdict('warn', 'space_low'),
            default => $verdict('ok', 'space_ok'),
        } + ['vars' => ['free' => human_bytes($f['room']['disk'])]];
    }

    // What creating a secret takes, measured: five times its size on MariaDB.
    $memory = $f['memory'] > 0 && $f['memory'] < 5 * $f['largest'];

    $company = static fn (string $name): array => $verdict(match ($f[$name]) {
        'off', 'ok' => 'ok',
        'no_local_admin' => 'warn',
        default => 'error',
    }, $name . '_' . $f[$name]);

    return [
        'https'    => $https,
        'root'     => $exposed ? $verdict('error', 'root_exposed') : $verdict('ok', 'root_ok'),
        'settings' => $f['misunderstood'] === []
            ? $verdict('ok', 'settings_ok')
            : $verdict('error', 'settings_wrong') + ['vars' => ['names' => implode(', ', $f['misunderstood'])]],
        'database' => $verdict($f['database'] === 'ok' ? 'ok' : 'error', 'database_' . $f['database']),
        'space'    => $space,
        'proxy'    => $proxy,
        'address'  => match (true) {
            $f['public_url'] === null => $verdict('ok', 'address_none'),
            $f['public_url'] === false => $verdict('error', 'address_invalid'),
            default => $verdict('ok', 'address_ok') + ['vars' => ['address' => $f['public_url']]],
        },
        'size'     => match (true) {
            $memory => $verdict('error', 'size_memory'),
            $f['post_max'] > 0 && $f['post_max'] < $f['max_size'] => $verdict('warn', 'size_capped'),
            default => $verdict('ok', 'size_ok'),
        },
        'clock'    => $f['clock_doubt'] === null ? $verdict('ok', 'clock_ok') : $verdict('warn', 'clock_jumped'),
        'cron'     => $cron,
        'mail'     => $mail,
        'directory' => $company('directory'),
        'sso'      => $company('sso'),
        'rules'    => $verdict($f['rules'] === 'invalid' ? 'error' : 'ok', 'rules_' . $f['rules']),
    ];
}

function worst_level(array $checks): string
{
    $levels = array_column($checks, 'level');
    foreach (LEVELS as $level) {
        if (in_array($level, $levels, true)) {
            return $level;
        }
    }
    return 'ok';
}

// Totals only. The keys name their label, under "admin." in the dictionaries.
function instance_overview(): array
{
    $secrets = db()->query(
        'SELECT COUNT(*) AS total, COUNT(gone) AS finished, SUM(CASE WHEN gone IS NULL AND expires IS NULL THEN 1 ELSE 0 END) AS endless FROM pastes'
    )->fetch();
    $size = db_driver()['size'](db());
    return [
        'php'      => PHP_VERSION,
        'engine'   => db_driver()['version'](db()),
        'size'     => $size === null ? t('secrets.unknown') : human_bytes($size),
        'accounts' => count_accounts(),
        'live'     => $secrets['total'] - $secrets['finished'],
        'finished' => $secrets['finished'],
        'endless'  => (int) $secrets['endless'],
        'accesses' => (int) db()->query('SELECT COUNT(*) FROM paste_reads')->fetchColumn(),
    ];
}

// Shown, never edited: whoever takes over an administrator's session must not
// be able to weaken the instance from there. Named one by one, so that a
// setting that is itself a secret does not end up on the page by default.
function visible_settings(): array
{
    $names = [
        'auth', 'api', 'server_encryption', 'trust_proxy', 'public_url', 'max_size', 'default_expiration', 'default_reads', 'max_lifetime', 'max_reads', 'access_log_max', 'access_log_days',
        'login_max_failures', 'login_max_failures_address', 'login_max_failures_account', 'login_window', 'invitation_hours', 'mail_from',
        'secrets_per_page', 'default_locale', 'session_name',
    ];
    $settings = [];
    foreach ($names as $name) {
        $value = config()[$name] ?? null;
        $settings[$name] = $name === 'max_size' ? human_bytes($value)
            : (is_string($value) ? $value : json_encode($value));
    }
    // Never the setting itself, which holds a password.
    $directory = ldap_settings(config());
    $settings['ldap'] = $directory === null ? 'null' : $directory['uri'];
    $provider = sso_settings(config());
    $settings['sso'] = $provider === null ? 'null' : $provider['issuer'];
    $settings['expirations'] = implode(', ', array_keys(config()['expirations']));
    return $settings;
}

// From what cannot wait to what can.
const LEVELS = ['critical', 'error', 'warn'];

// What cannot wait comes first.
function by_severity(array $checks): array
{
    uasort($checks, static fn (array $a, array $b): int
        => array_search($a['level'], LEVELS, true) <=> array_search($b['level'], LEVELS, true));
    return $checks;
}
