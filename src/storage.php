<?php
// How much room is left for the database, and who takes it.
declare(strict_types=1);

// Bytes left on its disk, and bytes its file already holds and will use again.
// Null when this server cannot tell: a database server has its own disk.
//
// @return array{disk:int,reusable:int}|null
function storage_room(): ?array
{
    return db_driver()['room'](db());
}

// Whether another secret, as large as allowed, may be written. Erasing one writes as
// much as it takes up: without this reserve, a full disk would leave nobody able to
// make room, nor to sign in.
function enough_room(?array $room, int $largest): bool
{
    return $room === null
        || ($room['disk'] >= 2 * $largest && $room['disk'] + $room['reusable'] >= 3 * $largest);
}

// Whether a write failed for want of room, as each engine says it.
function is_storage_full(Throwable $e): bool
{
    return $e instanceof PDOException
        && (($e->errorInfo[0] ?? '') === '53100' || in_array((int) ($e->errorInfo[1] ?? 0), [13, 1021, 1114], true));
}

// What the secrets of each account take up, the largest first. Every one of them is
// read for that, so nothing but the command line asks.
//
// @return list<array{username:?string,secrets:int,bytes:int}>
function space_by_account(): array
{
    $rows = db()->query(
        'SELECT u.username, COUNT(*) AS secrets, SUM(LENGTH(p.payload)) AS bytes
           FROM pastes p LEFT JOIN users u ON u.id = p.owner_id
          WHERE p.gone IS NULL GROUP BY p.owner_id, u.username ORDER BY bytes DESC'
    )->fetchAll();
    return array_map(static fn (array $row): array => [
        'username' => $row['username'], 'secrets' => (int) $row['secrets'], 'bytes' => (int) $row['bytes'],
    ], $rows);
}

// Files created by root lock the site out of its own SQLite database, and nothing
// shows until somebody creates a secret.
function refuse_root(): void
{
    $settings = db_settings(config()['db']);
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || $settings['driver'] !== 'sqlite') {
        return;
    }
    $owner = (int) @fileowner(dirname((string) $settings['path']));
    if ($owner === 0) {
        return;
    }
    $name = posix_getpwuid($owner)['name'] ?? "#$owner";
    fwrite(STDERR, "As root, this would lock the site out of its database, which belongs to $name. Run instead:\n"
        . "  runuser -u $name -- php " . implode(' ', array_map('escapeshellarg', $_SERVER['argv'])) . "\n");
    exit(1);
}
