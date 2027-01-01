<?php
// Headers and JSON answers. HTML pages are drawn by html.php.
declare(strict_types=1);

// What an administrator of the server may have to go back to: who did what to an
// account, and who was refused. Never anything about a secret.
function log_event(string $what): void
{
    error_log('StashBin: ' . preg_replace('/[[:cntrl:]]+/', ' ', $what));
}

// Every page starts here, which is why the way to HTTPS does too.
function security_headers(): void
{
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; manifest-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    // What frame-ancestors says, for a browser too old to know it.
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    // Nothing PHP serves here is worth keeping: the API's body is the
    // ciphertext itself, which would otherwise outlive a burnt secret in the
    // reader's disk cache, and the inventory carries the addresses of everyone
    // who opened a link. The stylesheet and the script are served by the web
    // server and keep their caching.
    header('Cache-Control: no-store');
    require_https();
}

function json_out(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES);
    // For assets/js/receive.js: files can take a while to arrive.
    header('X-Body-Size: ' . strlen($body));
    echo $body;
    exit;
}

// How a program may identify itself. Never sent to our own pages: a browser
// would answer it with a password dialog of its own.
function basic_challenge(): void
{
    header('WWW-Authenticate: Basic realm="StashBin", charset="UTF-8"');
}

// An API error. The "code" is stable and forms the contract with the
// JavaScript; the "error" beside it is translated, hence meant for display and
// nothing else. Comparing the message would make the client depend on the
// visitor's language.
//
// $message picks a more precise sentence than the code has of its own.
function json_error(int $status, string $code, array $vars = [], ?string $message = null): never
{
    json_out($status, ['error' => t('error.' . ($message ?? $code), $vars), 'code' => $code]);
}
