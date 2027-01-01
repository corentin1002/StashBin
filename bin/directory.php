#!/usr/bin/env php
<?php
// Tells whether the company's directory can be used, and why not.
//
//   php bin/directory.php          checks the "ldap" setting
//   php bin/directory.php alice    what it says of somebody, without a password

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

$settings = ldap_settings(config());
if ($settings === null) {
    fwrite(STDERR, "No directory is set up: see \"ldap\" in config.php.\n");
    exit(1);
}
try {
    $ldap = ldap_reader($settings);
    echo "Connected to {$settings['uri']}, encrypted, certificate verified.\n";
    foreach (array_filter([$settings['group'], $settings['admin_group']]) as $group) {
        if (!ldap_group_speaks($ldap, $settings, $group)) {
            throw new DirectoryUnavailable("the group $group shows no member: check its name, and what bind_dn may read");
        }
        echo "Group found: $group\n";
    }
    if (!isset($argv[1])) {
        exit(0);
    }
    $person = ldap_person($ldap, $settings, ldap_by_login($settings, $argv[1]));
} catch (DirectoryUnavailable $e) {
    fwrite(STDERR, ucfirst($e->getMessage()) . "\n");
    exit(1);
}
if ($person === null) {
    fwrite(STDERR, "Nobody answers to \"{$argv[1]}\", or their account is disabled.\n");
    exit(1);
}
printf(
    "%s\n  account name   %s\n  may sign in    %s\n  administrator  %s\n",
    $person['dn'],
    $person['name'],
    $person['member'] ? 'yes' : 'no',
    company_names_admins('ldap') ? ($person['admin'] ? 'yes' : 'no') : 'decided on the users page'
);
