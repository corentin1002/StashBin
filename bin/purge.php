#!/usr/bin/env php
<?php
// Wipes what has outlived its time. Meant for cron, in
// /etc/cron.d/stashbin:
//
//   */15 * * * *  www-data  php /var/www/StashBin/bin/purge.php >/dev/null
//
// An expired secret is refused to everyone from the second it expires, whether
// or not this runs. But its ciphertext is only wiped when somebody creates a
// secret, opens the inventory or follows the link — on a quiet instance, that
// can take a long time.
//
// Run it as the web server's user: files created by root in the SQLite
// directory would lock the site out of its own database.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';
refuse_root();

[$wiped, $forgotten] = run_purge('cron');
printf("%d expired secret(s) wiped.\n", $wiped);
printf("%d reader(s) forgotten.\n", $forgotten);
