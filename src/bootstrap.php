<?php
// The one file every page and command loads. It holds no logic of its own: each
// domain has its file, and nothing in them runs before being called, so their
// order does not matter.
declare(strict_types=1);

foreach ([
    'config',
    'database',
    'request',
    'response',
    'session',
    'credentials',
    'attempts',
    'ldap',
    'oidc',
    'sso',
    'company',
    'directory',
    'tokens',
    'accounts',
    'creation',
    'pastes',
    'reading',
    'rules',
    'encryption',
    'inventory',
    'storage',
    'maintenance',
    'mail',
    'theme',
    'health',
    'html',
    'i18n',
] as $domain) {
    require_once __DIR__ . "/$domain.php";
}

// The log shows how a crash was reached, never with what: a database failing
// during a sign-in would otherwise write the password there.
ini_set('zend.exception_ignore_args', '1');

// An error belongs in the log. A server without a php.ini writes it in the page,
// with the paths of our files, and under a 200.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
}

// An uncaught exception used to reach the visitor as a stack trace naming
// internal paths — under a 200, since the headers were already out, so a crash
// read as a success and a race condition hid behind it for as long as it did.
// The detail belongs in the server's log and nowhere else.
//
// On the command line there is no visitor to spare, and a caller that reads the
// exit code: handling an exception makes PHP leave with 0, which reported a
// failed cron job, or a test suite that crashed halfway, as a success.
set_exception_handler(static function (Throwable $e): void {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'StashBin: ' . $e->getMessage() . "\n");
        exit(1);
    }
    error_log('StashBin: ' . $e);
    // Bare text for a page: what draws one, or translates it, may be what broke.
    $api = basename((string) $_SERVER['SCRIPT_NAME']) === 'api.php';
    // A write that found no room changed nothing, and whoever reads should know it.
    $full = is_storage_full($e);
    if (!headers_sent()) {
        http_response_code($full ? 507 : 500);
        header('Content-Type: ' . ($api ? 'application/json' : 'text/plain') . '; charset=utf-8');
    }
    if ($full) {
        $said = t('error.storage_full');
        echo $api ? json_encode(['error' => $said, 'code' => 'storage_full'], JSON_UNESCAPED_SLASHES) : "StashBin: $said";
        return;
    }
    echo $api
        ? json_encode(['error' => 'internal error', 'code' => 'internal_error'], JSON_UNESCAPED_SLASHES)
        : 'StashBin: internal error. Please try again later.';
});
