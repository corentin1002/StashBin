#!/usr/bin/env php
<?php
// Tells whether single sign-on can be used, and why not.
//
//   php bin/sso.php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

$settings = sso_settings(config());
if ($settings === null) {
    fwrite(STDERR, "No provider is set up: see \"sso\" in config.php.\n");
    exit(1);
}
try {
    $provider = sso_provider($settings);
    echo "The provider answers: {$provider['issuer']}\n";
    // A renewal that cannot work. Being refused for that reason, and not for
    // who is asking, means the client secret is right.
    sso_tokens($settings, $provider, ['grant_type' => 'refresh_token', 'refresh_token' => 'none']);
    echo "It accepts the client secret.\n";
} catch (DirectoryUnavailable $e) {
    fwrite(STDERR, ucfirst($e->getMessage()) . "\n");
    exit(1);
}
$offline = $settings['offline'] && in_array('offline_access', (array) ($provider['scopes_supported'] ?? []), true);
echo $offline
    ? "It offers offline access: people who leave are noticed.\n"
    : "No offline access: people may have to sign in again every day.\n";
