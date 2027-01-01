<?php
// Reading the settings: config.php, then the environment on top of it.
declare(strict_types=1);

function config(): array
{
    static $config = null;
    if ($config === null) {
        $config = understood(env_overrides(require dirname(__DIR__) . '/config.php'));
    }
    return $config;
}

// The settings that are numbers: what is delivered, and the least that makes sense.
const NUMBERS = [
    'access_log_max' => [100, 0], 'access_log_days' => [90, 0], 'secrets_per_page' => [50, 1],
    'login_max_failures' => [10, 1], 'login_max_failures_address' => [50, 1], 'login_max_failures_account' => [50, 1],
    'login_window' => [900, 1], 'invitation_hours' => [72, 1],
];

// A number written in quotes is still a number. One that makes no sense is replaced by
// what is delivered and named under "misunderstood", for the administration page: a
// typo stopped every creation, and no message led to it. The rules for new secrets are
// another matter, see creation_rules().
function understood(array $config): array
{
    $wrong = [];
    foreach (NUMBERS as $name => [$delivered, $least]) {
        $value = $config[$name] ?? ($name === 'access_log_days' ? null : $delivered);
        if (is_string($value) && preg_match('/^\s*\d{1,12}\s*$/D', $value) === 1) {
            $value = (int) $value;
        }
        if ((!is_int($value) || $value < $least) && !($value === null && $name === 'access_log_days')) {
            $wrong[] = $name;
            $value = $delivered;
        }
        $config[$name] = $value;
    }
    $size = written_size($config['max_size'] ?? '14M');
    if ($size === null) {
        $wrong[] = 'max_size';
        $size = 14 * 1024 ** 2;
    }
    return ['max_size' => $size, 'misunderstood' => $wrong] + $config;
}

// "14M", "14 MB" or a number of bytes; null for what is none of these.
function written_size(mixed $value): ?int
{
    if (!is_int($value) && !is_string($value)) {
        return null;
    }
    if (preg_match('/^\s*(\d{1,15})\s*(?:([kmg])i?)?b?\s*$/iD', (string) $value, $m) !== 1 || (int) $m[1] === 0) {
        return null;
    }
    return (int) $m[1] * ['' => 1, 'k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower($m[2] ?? '')];
}

// The details of "ldap" and "sso" that are numbers; a variable only holds text.
const COUNTED = ['max_failures', 'lockout_reset', 'recheck', 'grace'];

// Applies environment overrides on top of config.php, which holds nothing but
// literal values. A variable that is absent or empty overrides nothing: the
// file remains the reference.
//
// A separate function rather than a few lines inside config(), because that one
// memoises: this is the only point where reading the environment can be tested
// without starting a new process.
function env_overrides(array $config): array
{
    // The setting used to be nothing but a path, and still may be: the variable
    // keeps that meaning. On a database reached over the network it is simply
    // not the setting that decides anything.
    $db = getenv('STASHBIN_DB');
    if (is_string($db) && $db !== '') {
        $config['db'] = is_array($config['db']) ? ['path' => $db] + $config['db'] : $db;
    }

    // One variable per connection detail, because a container is configured
    // with variables and config.php is mounted read-only. Naming any of them
    // settles the shape of the setting, whatever the file holds.
    $connection = [
        'STASHBIN_DB_DRIVER'  => 'driver',
        'STASHBIN_DB_HOST'    => 'host',
        'STASHBIN_DB_PORT'    => 'port',
        'STASHBIN_DB_NAME'    => 'name',
        'STASHBIN_DB_USER'    => 'user',
        'STASHBIN_DB_PASS'    => 'pass',
        'STASHBIN_DB_SOCKET'  => 'socket',
        'STASHBIN_DB_CHARSET' => 'charset',
    ];
    foreach ($connection as $variable => $key) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $config['db'] = db_settings($config['db']);
            $config['db'][$key] = $value;
        }
    }

    $directory = [
        'STASHBIN_LDAP_URI'         => 'uri',
        'STASHBIN_LDAP_TYPE'        => 'type',
        'STASHBIN_LDAP_CA'          => 'ca',
        'STASHBIN_LDAP_BASE'        => 'base',
        'STASHBIN_LDAP_BIND_DN'     => 'bind_dn',
        'STASHBIN_LDAP_BIND_PASS'   => 'bind_pass',
        'STASHBIN_LDAP_GROUP'       => 'group',
        'STASHBIN_LDAP_ADMIN_GROUP' => 'admin_group',
        'STASHBIN_LDAP_FILTER'      => 'filter',
        'STASHBIN_LDAP_MAX_FAILURES'  => 'max_failures',
        'STASHBIN_LDAP_LOCKOUT_RESET' => 'lockout_reset',
        'STASHBIN_LDAP_RECHECK'     => 'recheck',
        'STASHBIN_LDAP_GRACE'       => 'grace',
    ];
    foreach ($directory as $variable => $key) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $config['ldap'] = [$key => ctype_digit($value) && in_array($key, COUNTED, true) ? (int) $value : $value] + (is_array($config['ldap'] ?? null) ? $config['ldap'] : []);
        }
    }
    $starttls = getenv('STASHBIN_LDAP_STARTTLS');
    if (is_string($starttls) && $starttls !== '') {
        $config['ldap'] = ['starttls' => in_array(strtolower($starttls), ['1', 'true', 'on', 'yes'], true)]
            + (is_array($config['ldap'] ?? null) ? $config['ldap'] : []);
    }

    $provider = [
        'STASHBIN_SSO_ISSUER'        => 'issuer',
        'STASHBIN_SSO_CLIENT_ID'     => 'client_id',
        'STASHBIN_SSO_CLIENT_SECRET' => 'client_secret',
        'STASHBIN_SSO_LABEL'         => 'label',
        'STASHBIN_SSO_GROUP'         => 'group',
        'STASHBIN_SSO_ADMIN_GROUP'   => 'admin_group',
        'STASHBIN_SSO_GROUPS_CLAIM'  => 'groups_claim',
        'STASHBIN_SSO_NAME'          => 'name',
        'STASHBIN_SSO_CA'            => 'ca',
        'STASHBIN_SSO_SCOPE'         => 'scope',
        'STASHBIN_SSO_RECHECK'       => 'recheck',
        'STASHBIN_SSO_GRACE'         => 'grace',
    ];
    foreach ($provider as $variable => $key) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $config['sso'] = [$key => ctype_digit($value) && in_array($key, COUNTED, true) ? (int) $value : $value] + (is_array($config['sso'] ?? null) ? $config['sso'] : []);
        }
    }

    $offline = getenv('STASHBIN_SSO_OFFLINE');
    if (is_string($offline) && $offline !== '') {
        $config['sso'] = ['offline' => in_array(strtolower($offline), ['1', 'true', 'on', 'yes'], true)]
            + (is_array($config['sso'] ?? null) ? $config['sso'] : []);
    }

    // An explicit comparison rather than a "?:": "0" is falsy in PHP, and that
    // is precisely the value meant to disable authentication.
    $auth = getenv('STASHBIN_AUTH');
    if (is_string($auth) && $auth !== '') {
        $config['auth'] = !in_array(strtolower($auth), ['0', 'false', 'off', 'no'], true);
    }

    $size = getenv('STASHBIN_MAX_SIZE');
    if (is_string($size) && $size !== '') {
        $config['max_size'] = $size;
    }

    // Left as it is when it is not a number: creation_rules() refuses it by name.
    foreach (['STASHBIN_MAX_LIFETIME' => 'max_lifetime', 'STASHBIN_MAX_READS' => 'max_reads'] as $variable => $key) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $config[$key] = preg_match('/^\d{1,12}$/D', $value) === 1 ? (int) $value : $value;
        }
    }

    $locale = getenv('STASHBIN_LOCALE');
    if (is_string($locale) && $locale !== '') {
        $config['default_locale'] = strtolower($locale);
    }

    foreach (['STASHBIN_MAIL_FROM' => 'mail_from', 'STASHBIN_PUBLIC_URL' => 'public_url'] as $variable => $key) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $config[$key] = $value;
        }
    }

    // Same shape as STASHBIN_AUTH, and for the same reason: the value that
    // matters most is the falsy one, which "?:" would swallow.
    $proxy = getenv('STASHBIN_TRUST_PROXY');
    if (is_string($proxy) && $proxy !== '') {
        $config['trust_proxy'] = !in_array(strtolower($proxy), ['0', 'false', 'off', 'no'], true);
    }

    foreach (['STASHBIN_API' => 'api', 'STASHBIN_SERVER_ENCRYPTION' => 'server_encryption'] as $variable => $key) {
        $value = getenv($variable);
        if (is_string($value) && $value !== '') {
            $config[$key] = in_array(strtolower($value), ['1', 'true', 'on', 'yes'], true);
        }
    }

    return $config;
}

// Only a literal false opens the instance. Anything else — 1, "true", a key
// deleted by accident — is a mistake in the file, and a mistake must leave the
// door shut: comparing to true instead would open creation to everyone.
function auth_required(array $config): bool
{
    return ($config['auth'] ?? true) !== false;
}

function auth_enabled(): bool
{
    return auth_required(config());
}
