<?php
// What has to happen with time passing, whether a visit or cron asks for it.
declare(strict_types=1);

// Retires expired secrets (on creations, visits to the inventory, and by bin/purge.php). They stop
// being readable the moment they expire, wherever they are read from: this only
// decides what is left behind. Returns how many were wiped.
function purge_expired(): int
{
    return atomically(static function (): int {
        $now = time();
        $owned = db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = 'expired'
             WHERE expires IS NOT NULL AND expires < ? AND gone IS NULL AND owner_id IS NOT NULL"
        );
        $owned->execute([$now, $now]);
        $orphans = db()->prepare(
            'DELETE FROM pastes WHERE expires IS NOT NULL AND expires < ? AND owner_id IS NULL'
        );
        $orphans->execute([$now]);
        return $owned->rowCount() + $orphans->rowCount();
    });
}

// Wipes what was kept for readers who never came back. Nobody could be given it since
// its time ran out: see resumes_reading().
function purge_readings(): int
{
    return atomically(static function (): int {
        $orphans = db()->prepare('DELETE FROM pastes WHERE reading_until < ? AND gone IS NOT NULL AND owner_id IS NULL');
        $orphans->execute([time()]);
        $owned = db()->prepare("UPDATE pastes SET payload = '', pwd = 0, reading_hash = NULL, reading_until = NULL
             WHERE reading_until < ? AND gone IS NOT NULL");
        $owned->execute([time()]);
        return $orphans->rowCount() + $owned->rowCount();
    });
}

// Forgets who read what, once it is old enough: the address and the browser go,
// the date and the outcome stay. Deleting the row instead would turn "read
// once" back into "never read", which is a lie the creator would act upon.
// Null keeps them for as long as the entry stays.
function forget_readers(?int $days): int
{
    if ($days === null) {
        return 0;
    }
    return atomically(static function () use ($days): int {
        $stmt = db()->prepare('UPDATE paste_reads SET ip = NULL, agent = NULL WHERE ip IS NOT NULL AND at < ?');
        $stmt->execute([time() - $days * 86400]);
        return $stmt->rowCount();
    });
}

// Whether the clock can be believed enough to erase what it says has expired. When it
// moves three days at once, either nobody came or the server is mistaken: nothing is
// erased for a day, or until the clock comes back. An expired secret stays unreadable
// all the same.
const CLOCK_JUMP = 3 * 86400;

function clock_trusted(int $now): bool
{
    $last = last_milestone('clock');
    $doubt = last_milestone('clock_doubt');
    if ($doubt === null && $last !== null && $now - $last > CLOCK_JUMP) {
        milestone('clock_doubt', $now);
        error_log('StashBin: the clock moved by more than three days since the last visit. Nothing that expired is erased for a day.');
        return false;
    }
    if ($doubt !== null && $now >= $doubt - 3600 && $now - $doubt < 86400) {
        return false;
    }
    trust_clock($now);
    return true;
}

function trust_clock(int $now): void
{
    db()->exec("DELETE FROM milestones WHERE name = 'clock_doubt'");
    milestone('clock', $now);
}

// Wipes and forgets everything that is due, and remembers who asked: "cron" for
// bin/purge.php, "web" for a visit. That is how the administration page can tell
// a background job that runs from one that was never set up, or has stopped.
//
// @return array{int,int} secrets wiped, readers forgotten
function run_purge(string $by): array
{
    $done = [purge_readings(), 0];
    if (clock_trusted(time())) {
        $done[0] += purge_expired();
        // Counted in days, and it goes through the whole log on MariaDB and MySQL: once
        // an hour is enough for a visit.
        if ($by === 'cron' || abs(time() - (last_milestone('forgotten') ?? 0)) >= 3600) {
            $done[1] = forget_readers(config()['access_log_days']);
            milestone('forgotten');
        }
        db()->prepare('DELETE FROM remembered_logins WHERE expires <= ?')->execute([time()]);
    }
    milestone('purge_' . $by);
    return $done;
}

// Notes that something happened now. Updated first and inserted if there was
// nothing to update, an upsert being spelled differently by every engine. MySQL
// also reports no change for a row already holding the same second, hence the
// duplicate that is expected and ignored.
function milestone(string $name, ?int $at = null): void
{
    $at ??= time();
    $stmt = db()->prepare('UPDATE milestones SET at = ? WHERE name = ?');
    $stmt->execute([$at, $name]);
    if ($stmt->rowCount() > 0) {
        return;
    }
    try {
        db()->prepare('INSERT INTO milestones (name, at) VALUES (?, ?)')->execute([$name, $at]);
    } catch (PDOException $e) {
        if (!is_duplicate($e)) {
            throw $e;
        }
    }
}

function last_milestone(string $name): ?int
{
    $stmt = db()->prepare('SELECT at FROM milestones WHERE name = ?');
    $stmt->execute([$name]);
    $at = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $at === false ? null : (int) $at;
}

// The line to put in a crontab. The binary is PHP's own directory's: the one
// serving this page may be php-fpm, which runs no script.
function cron_line(): string
{
    $php = PHP_BINDIR . '/php';
    return '*/15 * * * * ' . (@is_executable($php) ? $php : 'php') . ' '
        // Quoted by hand: some hosts disable escapeshellarg().
        . "'" . str_replace("'", "'\\''", dirname(__DIR__) . '/bin/purge.php') . "' >/dev/null";
}

// The account PHP runs as, which the job must run as too, or null when this PHP
// cannot tell.
function system_user(): ?string
{
    if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
        return null;
    }
    return posix_getpwuid(posix_geteuid())['name'] ?? null;
}

// Secrets past their time whose ciphertext is still there.
function count_overdue(): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM pastes WHERE expires < ? AND gone IS NULL');
    $stmt->execute([time()]);
    return (int) $stmt->fetchColumn();
}
