<?php
// Unit tests of the functions in src/, without going through HTTP.
declare(strict_types=1);

require __DIR__ . '/lib.php';

// Isolated database: config() memoises on its first call, so the variable must
// be set before bootstrap.php is loaded.
//
// A file of its own, whatever the instance under test runs on: what follows
// reads the schema through PRAGMA, so the connection details an instance may
// have been started with are dropped here. The engine-independent half of that
// work is checked further down, and the suites that go through HTTP are the
// ones running against the configured engine.
$dbPath = sys_get_temp_dir() . '/stashbin-unit-' . getmypid() . '.sqlite';
putenv("STASHBIN_DB=$dbPath");
foreach (['DRIVER', 'HOST', 'PORT', 'NAME', 'USER', 'PASS', 'SOCKET', 'CHARSET'] as $detail) {
    putenv("STASHBIN_DB_$detail");
}
putenv('STASHBIN_MAIL_FROM');
putenv('STASHBIN_API');
register_shutdown_function(static function () use ($dbPath) {
    foreach ([$dbPath, "$dbPath-wal", "$dbPath-shm"] as $f) {
        @unlink($f);
    }
});

require dirname(__DIR__) . '/src/bootstrap.php';

// The files below share the variables above, and run in this order.
foreach (parts('unit', [
    'html',
    'config',
    'database',
    'migration',
    'creation',
    'pastes',
    'rules',
    'health',
    'ldap',
    'oidc',
    'request',
    'credentials',
    'tokens',
    'mail',
    'session',
    'i18n',
    'theme',
    'documentation',
]) as $part) {
    require $part;
}

exit(summary('Unit tests'));
