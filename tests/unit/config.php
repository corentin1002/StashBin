<?php
// src/config.php
declare(strict_types=1);

group('Configuration — config()');

test('exposes the expected keys', function () {
    $c = config();
    foreach (['db', 'auth', 'max_size', 'expirations', 'default_expiration', 'session_name'] as $k) {
        assert_true(array_key_exists($k, $c), "\"$k\" key present");
    }
});

test('honours the STASHBIN_DB environment variable', function () {
    assert_eq(getenv('STASHBIN_DB'), config()['db'], 'database path overridden');
});

test('offers four lifetimes, none of them without an end', function () {
    $e = config()['expirations'];
    assert_eq(['1h', '1d', '1w', '1m'], array_keys($e), 'set of lifetimes');
    assert_eq(3600, $e['1h'], 'one hour');
    assert_eq(86400, $e['1d'], 'one day');
    assert_eq(604800, $e['1w'], 'one week');
    assert_eq(2592000, $e['1m'], 'one month');
});

test('the default lifetime is one of the lifetimes on offer', function () {
    assert_true(
        array_key_exists(config()['default_expiration'], config()['expirations']),
        'default_expiration points at an existing lifetime'
    );
});

test('settings are read once, and stay the same for the whole request', function () {
    $before = config()['default_locale'];
    putenv('STASHBIN_LOCALE=xx');
    $during = config()['default_locale'];
    putenv('STASHBIN_LOCALE');
    assert_eq($before, $during, 'unmoved by a later change');
});

// ---------------------------------------------------------------------------
group('Optional authentication — auth_enabled()');

test('requires authentication as long as nothing disables it', function () {
    assert_eq(true, config()['auth'], '"auth" key true by default');
    assert_true(auth_enabled(), 'auth_enabled() follows the configuration');
});

test('only a literal false opens the instance', function () {
    assert_eq(false, auth_required(['auth' => false]), 'the documented way to open it');
    foreach ([true, 1, 'true', 'yes', 0, '', null, 'false'] as $value) {
        assert_eq(true, auth_required(['auth' => $value]), 'still locked with ' . var_export($value, true));
    }
    assert_eq(true, auth_required([]), 'still locked when the key is missing');
});

test('is_authorized() requires an open session when authentication is on', function () {
    assert_true(!is_authorized(), 'no session, hence no right to create');
});

// ---------------------------------------------------------------------------
group('Environment overrides — env_overrides()');

// config.php holds nothing but literal values: env_overrides() is what decides
// whether the environment wins, and under what conditions.
$base = ['db' => '/chemin/du/fichier.sqlite', 'auth' => true];

test('STASHBIN_AUTH disables authentication on a negative value', function () use ($base) {
    try {
        foreach (['0', 'false', 'off', 'no', 'FALSE', 'Off'] as $value) {
            putenv("STASHBIN_AUTH=$value");
            assert_eq(false, env_overrides($base)['auth'], "\"$value\" disables authentication");
        }
    } finally {
        putenv('STASHBIN_AUTH');
    }
});

test('the API only opens when told so without ambiguity', function () {
    assert_true(!api_open(config()), 'closed as delivered');
    assert_true(!api_open([]), 'closed with a config.php from before the setting');
    foreach ([1, 'true', null, false] as $value) {
        assert_true(!api_open(['api' => $value]), 'still closed with ' . var_export($value, true));
    }
    assert_true(api_open(['api' => true]), 'the documented way');
    foreach (['1' => true, 'on' => true, '0' => false, 'maybe' => false] as $value => $expected) {
        putenv("STASHBIN_API=$value");
        assert_eq($expected, env_overrides(['db' => 'x'])['api'], "\"$value\" in the environment");
    }
    putenv('STASHBIN_API');
});

test('the server only encrypts when told so without ambiguity', function () {
    assert_true(!server_encryption(config()), 'not by default');
    foreach ([1, 'true', null, false] as $value) {
        assert_true(!server_encryption(['server_encryption' => $value]), 'still off with ' . var_export($value, true));
    }
    assert_true(server_encryption(['server_encryption' => true, 'api' => true]), 'the documented way');
    assert_true(!server_encryption(['server_encryption' => true]), 'and nobody can ask it while the API is closed');
    foreach (['1' => true, 'on' => true, '0' => false, 'maybe' => false] as $value => $expected) {
        putenv("STASHBIN_SERVER_ENCRYPTION=$value");
        assert_eq($expected, env_overrides(['db' => 'x'])['server_encryption'], "\"$value\" in the environment");
    }
    putenv('STASHBIN_SERVER_ENCRYPTION');
});

test('any other STASHBIN_AUTH value leaves authentication on', function () use ($base) {
    // The trap: "0" is falsy in PHP, so a "?:" on the file's value would drag
    // precisely the case meant to disable back to true.
    try {
        foreach (['1', 'true', 'on', 'aye', 'yes', 'maybe'] as $value) {
            putenv("STASHBIN_AUTH=$value");
            assert_eq(true, env_overrides($base)['auth'], "\"$value\" leaves authentication on");
        }
    } finally {
        putenv('STASHBIN_AUTH');
    }
});

test('an absent or empty variable overrides nothing', function () {
    $file = ['db' => '/valeur/du/fichier.sqlite', 'auth' => false];
    $saved = getenv('STASHBIN_DB');
    try {
        putenv('STASHBIN_DB');
        putenv('STASHBIN_AUTH');
        assert_eq($file, env_overrides($file), 'file values kept');
        putenv('STASHBIN_DB=');
        putenv('STASHBIN_AUTH=');
        assert_eq($file, env_overrides($file), 'an empty variable does not overwrite the file');
    } finally {
        putenv('STASHBIN_AUTH');
        putenv(is_string($saved) ? "STASHBIN_DB=$saved" : 'STASHBIN_DB');
    }
});

test('STASHBIN_TRUST_PROXY follows the same rules as STASHBIN_AUTH', function () use ($base) {
    try {
        foreach (['0', 'false', 'off', 'no', 'FALSE'] as $value) {
            putenv("STASHBIN_TRUST_PROXY=$value");
            assert_eq(false, env_overrides($base)['trust_proxy'] ?? null, "\"$value\" trusts nothing");
        }
        foreach (['1', 'true', 'on', 'yes'] as $value) {
            putenv("STASHBIN_TRUST_PROXY=$value");
            assert_eq(true, env_overrides($base)['trust_proxy'] ?? null, "\"$value\" trusts the proxy");
        }
        putenv('STASHBIN_TRUST_PROXY');
        assert_true(!array_key_exists('trust_proxy', env_overrides($base)), 'absent, it decides nothing');
    } finally {
        putenv('STASHBIN_TRUST_PROXY');
    }
});

test('STASHBIN_DB replaces the database path', function () use ($base) {
    $saved = getenv('STASHBIN_DB');
    try {
        putenv('STASHBIN_DB=/ailleurs/base.sqlite');
        assert_eq('/ailleurs/base.sqlite', env_overrides($base)['db'], 'path overridden');
    } finally {
        putenv(is_string($saved) ? "STASHBIN_DB=$saved" : 'STASHBIN_DB');
    }
});

test('STASHBIN_PUBLIC_URL gives the address of the site', function () {
    putenv('STASHBIN_PUBLIC_URL=https://example.org/stash');
    $config = env_overrides(['db' => 'x', 'public_url' => '']);
    putenv('STASHBIN_PUBLIC_URL');
    assert_eq('https://example.org/stash', $config['public_url'], 'over the file');
});

test('STASHBIN_MAIL_FROM names the sender of emails', function () {
    putenv('STASHBIN_MAIL_FROM=stashbin@example.org');
    $config = env_overrides(['db' => 'x', 'mail_from' => '']);
    putenv('STASHBIN_MAIL_FROM');
    assert_eq('stashbin@example.org', $config['mail_from'], 'over the file');
});

test('a number written differently is understood, and one that makes no sense is named and replaced', function () {
    foreach (['14M' => 14, '14MB' => 14, '14 MB' => 14, '14MiB' => 14, '14mb' => 14] as $written => $megabytes) {
        assert_eq($megabytes * 1024 ** 2, written_size($written), $written);
    }
    assert_eq([512, 512, null, null, null], array_map('written_size', [512, '512 B', 'a lot', '-5M', '0']), 'others');

    $read = understood(['max_size' => '14 megs', 'access_log_days' => '30', 'secrets_per_page' => 0, 'login_window' => false] + config());
    assert_eq(['secrets_per_page', 'login_window', 'max_size'], $read['misunderstood'], 'named');
    assert_eq([14 * 1024 ** 2, 30, 50, 900], [$read['max_size'], $read['access_log_days'], $read['secrets_per_page'], $read['login_window']], 'and the instance goes on');
    assert_eq(null, understood(['access_log_days' => null] + config())['access_log_days'], 'null keeps its meaning');
    assert_eq([], config()['misunderstood'], 'nothing to say about what is delivered');
});

test('the size limit is a number of bytes, or a number of megabytes', function () {
    foreach (['2097152' => 2097152, '14M' => 14 * 1024 ** 2, '512k' => 524288, '1G' => 1024 ** 3] as $written => $bytes) {
        assert_eq($bytes, ini_bytes((string) $written), (string) $written);
    }
    putenv('STASHBIN_MAX_SIZE=5M');
    $config = env_overrides(['db' => 'x', 'max_size' => 2097152]);
    putenv('STASHBIN_MAX_SIZE');
    assert_eq('5M', $config['max_size'], 'and the variable wins over the file');
});

test('STASHBIN_LOCALE names the fallback language', function () {
    putenv('STASHBIN_LOCALE=FR');
    $config = env_overrides(['db' => 'x', 'default_locale' => 'en']);
    putenv('STASHBIN_LOCALE');
    assert_eq('fr', $config['default_locale'], 'over the file, whatever the case');
});

test('a container can set every detail of the directory and of single sign-on', function () {
    $given = [
        'STASHBIN_LDAP_URI' => 'ldaps://d', 'STASHBIN_LDAP_FILTER' => '(a=b)', 'STASHBIN_LDAP_RECHECK' => '60', 'STASHBIN_LDAP_MAX_FAILURES' => '3', 'STASHBIN_LDAP_GROUP' => '12',
        'STASHBIN_SSO_ISSUER' => 'https://p', 'STASHBIN_SSO_SCOPE' => 'openid groups', 'STASHBIN_SSO_OFFLINE' => '0', 'STASHBIN_SSO_GRACE' => '3600',
    ];
    foreach ($given as $name => $value) {
        putenv("$name=$value");
    }
    try {
        $config = env_overrides(['db' => 'x']);
        $ldap = ldap_settings($config);
        $sso = sso_settings($config);
        assert_eq(['(a=b)', 60, 3, '12'], [$ldap['filter'], $ldap['recheck'], $ldap['max_failures'], $ldap['group']], 'numbers as numbers, names as text');
        assert_eq(['openid groups', false, 3600], [$sso['scope'], $sso['offline'], $sso['grace']], 'the same for the provider');
    } finally {
        array_map('putenv', array_keys($given));
    }
});
