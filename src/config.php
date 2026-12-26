<?php
// Reading the settings: config.php, then the environment on top of it.
declare(strict_types=1);

function config(): array
{
    static $config = null;
    if ($config === null) {
        $config = env_overrides(require dirname(__DIR__) . '/config.php');
    }
    return $config;
}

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

    // An explicit comparison rather than a "?:": "0" is falsy in PHP, and that
    // is precisely the value meant to disable authentication.
    $auth = getenv('STASHBIN_AUTH');
    if (is_string($auth) && $auth !== '') {
        $config['auth'] = !in_array(strtolower($auth), ['0', 'false', 'off', 'no'], true);
    }

    $locale = getenv('STASHBIN_LOCALE');
    if (is_string($locale) && $locale !== '') {
        $config['default_locale'] = strtolower($locale);
    }

    $sender = getenv('STASHBIN_MAIL_FROM');
    if (is_string($sender) && $sender !== '') {
        $config['mail_from'] = $sender;
    }

    // Same shape as STASHBIN_AUTH, and for the same reason: the value that
    // matters most is the falsy one, which "?:" would swallow.
    $proxy = getenv('STASHBIN_TRUST_PROXY');
    if (is_string($proxy) && $proxy !== '') {
        $config['trust_proxy'] = !in_array(strtolower($proxy), ['0', 'false', 'off', 'no'], true);
    }

    $encryption = getenv('STASHBIN_SERVER_ENCRYPTION');
    if (is_string($encryption) && $encryption !== '') {
        $config['server_encryption'] = in_array(strtolower($encryption), ['1', 'true', 'on', 'yes'], true);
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
