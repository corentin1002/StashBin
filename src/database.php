<?php
// The connection, the schema, and the engine chosen for this instance. What
// each engine spells its own way lives in src/db/.
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = db_driver()['connect'](db_settings(config()['db']));
        if (!schema_ready($pdo)) {
            migrate_schema($pdo);
        }
    }
    return $pdo;
}

// Whether migrate_schema() has already been through, asked with a single query
// that reads nothing. Creating tables "if they do not exist" is cheap in a file,
// but over a network it is a round trip and a lock for each, on every request.
//
// The question names what the migration adds LAST: finding that means all the
// rest is there. Whoever adds something to the schema has to add it before, and
// have this look for it.
function schema_ready(PDO $pdo): bool
{
    try {
        $pdo->query(
            'SELECT p.pwd, p.reads_left, p.link_hash, p.reading_hash, p.reading_until, r.token_hash, a.bucket, u.is_admin, u.invite_by, u.session_epoch, u.source,
                    u.external_id, u.verified, u.left_at, m.at, t.last_used, g.asked
               FROM pastes p, remembered_logins r, login_attempts a, users u, milestones m,
                    api_tokens t, sso_grants g LIMIT 0'
        )->closeCursor();
        return true;
    } catch (PDOException) {
        return false;
    }
}

// Creates what is missing, on an empty database as well as on one that predates
// the creator's inventory. There is no migration table: a database describes its
// own schema, which is a more reliable answer to "which version is this" than a
// number we would have to remember to bump.
function migrate_schema(PDO $pdo): void
{
    db_driver()['migrate']($pdo);
}

// The "db" setting in the shape the drivers expect. A bare string means SQLite
// and the file it names: that is how the setting has always been written, and
// nothing obliges an instance that is happy with it to write anything else.
function db_settings(mixed $setting): array
{
    $db = is_array($setting) ? $setting : ['path' => (string) $setting];
    $db['driver'] = strtolower(trim((string) ($db['driver'] ?? 'sqlite')));
    return $db;
}

// The databases on offer: one file per engine in src/db/. Adding one means
// dropping a file there, without touching the code — the same arrangement as
// src/lang/, for the same reason.
function available_db_drivers(): array
{
    static $drivers = null;
    if ($drivers === null) {
        $drivers = [];
        foreach (glob(__DIR__ . '/db/*.php') ?: [] as $file) {
            $drivers[] = basename($file, '.php');
        }
        sort($drivers);
    }
    return $drivers;
}

// MariaDB and MySQL are one wire protocol, one PDO driver and one dialect: both
// names lead to the same file rather than to a copy of it kept in step by hand.
// PostgreSQL goes by its own name, and the file by PDO's.
function db_driver_file(string $name): string
{
    return ['mariadb' => 'mysql', 'postgresql' => 'pgsql', 'postgres' => 'pgsql'][$name] ?? $name;
}

// Whether a write was refused because the row is already there. PostgreSQL says
// which constraint was broken; the others only that one was.
function is_duplicate(PDOException $e): bool
{
    return in_array((string) $e->getCode(), ['23000', '23505'], true);
}

// The name becomes a file path, so it is only read once it is known to be one of
// the files that are there. An unknown engine stops the request outright: it can
// only be a typo, and carrying on would mean starting with no storage at all.
function load_db_driver(string $name): array
{
    $file = db_driver_file($name);
    if (!in_array($file, available_db_drivers(), true)) {
        throw new RuntimeException(
            "Unknown database driver \"$name\". Available: " . implode(', ', available_db_drivers())
        );
    }
    return require __DIR__ . '/db/' . $file . '.php';
}

function db_driver(): array
{
    static $driver = null;
    if ($driver === null) {
        $driver = load_db_driver(db_settings(config()['db'])['driver']);
    }
    return $driver;
}

// A piece of SQL the engines spell differently, taken from src/db/<driver>.php.
// It is interpolated into a query rather than bound to it, so it may only ever
// come from those files: nothing derived from a request has any business here.
function sql(string $name, string ...$arguments): string
{
    $fragment = db_driver()[$name] ?? throw new RuntimeException("No \"$name\" fragment in this driver.");
    return is_callable($fragment) ? $fragment(...$arguments) : (string) $fragment;
}

// Runs $work whole or not at all. Joins the transaction already open, if any.
//
// $work may run several times, so it must do nothing but talk to the database:
// when two transactions wait for each other, the engine cancels one of them and
// expects it to start again.
function atomically(callable $work): mixed
{
    if (db()->inTransaction()) {
        return $work();
    }
    for ($attempt = 1; ; $attempt++) {
        db()->beginTransaction();
        try {
            $result = $work();
            db()->commit();
            return $result;
        } catch (Throwable $e) {
            // Already closed when the engine cancelled it by itself.
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            if ($attempt === 10 || !$e instanceof PDOException || !is_deadlock($e)) {
                throw $e;
            }
            usleep(random_int(1, 10) * 1000 * $attempt);
        }
    }
}

// 40001 for MariaDB and MySQL, 40P01 for PostgreSQL; MariaDB also has 1020, "record
// has changed since last read", without a code of its own. SQLite has no such
// thing: a single one writes at a time.
function is_deadlock(PDOException $e): bool
{
    return in_array((string) $e->getCode(), ['40001', '40P01'], true)
        || ($e->errorInfo[1] ?? null) === 1020;
}
