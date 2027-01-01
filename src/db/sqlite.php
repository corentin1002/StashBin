<?php
// SQLite driver — the default, and the only one that needs no server.
//
// One file per engine in this directory, each returning the array below;
// src/database.php knows that shape and nothing else about any engine. Adding
// a database means dropping a file here, as adding a language means dropping
// one in src/lang/.
//
//   connect   builds the PDO connection from the "db" setting, in array form
//   migrate   creates what is missing, and is harmless once it is not
//   integer   forces an expression to be compared as a number
//   sequence  a column ordering rows by insertion, to break a tie on a date
//   version   what the engine calls itself, for the administration page
//   size      bytes the database takes up, or null when it will not say
//   room      bytes left for it, as storage_room() describes them, or null
//
// integer and sequence are SQL fragments interpolated into queries: they come from
// this file and never from a request.
declare(strict_types=1);

// json_extract() returns SQLite's own 1 and 0 for a JSON true and false, and
// raises on the empty string a headstone carries — hence the guard, without
// which reading the flag would die on the first finished secret.
$jsonBool = static fn (string $column, string $path): string
    => "CASE WHEN json_valid($column) THEN json_extract($column, '$path') END";

$migrate = static function (PDO $pdo) use ($jsonBool): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        pass_hash TEXT NOT NULL,
        created INTEGER NOT NULL,
        is_admin INTEGER NOT NULL DEFAULT 0,
        disabled INTEGER NOT NULL DEFAULT 0,
        last_login INTEGER,
        invite_hash TEXT,
        invite_expires INTEGER,
        invite_by INTEGER,
        session_epoch INTEGER NOT NULL DEFAULT 0,
        source TEXT NOT NULL DEFAULT 'local',
        external_id TEXT,
        verified INTEGER,
        left_at INTEGER
    )");
    // A secret whose owner's account is deleted keeps working: the links
    // handed out are still valid, they simply stop appearing in anyone's
    // list.
    $pdo->exec('CREATE TABLE IF NOT EXISTS pastes (
        id TEXT PRIMARY KEY,
        payload TEXT NOT NULL,
        burn INTEGER NOT NULL DEFAULT 0,
        delete_hash TEXT NOT NULL,
        created INTEGER NOT NULL,
        expires INTEGER,
        owner_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
        gone INTEGER,
        gone_cause TEXT,
        pwd INTEGER NOT NULL DEFAULT 0,
        reads_left INTEGER
    )');
    // One row per access to a secret's payload. Deleting the secret for
    // good takes its log with it.
    $pdo->exec('CREATE TABLE IF NOT EXISTS paste_reads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        paste_id TEXT NOT NULL REFERENCES pastes(id) ON DELETE CASCADE,
        at INTEGER NOT NULL,
        outcome TEXT NOT NULL,
        ip TEXT,
        agent TEXT
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS paste_reads_by_paste ON paste_reads (paste_id, at)');
    // Finds the readers still to be forgotten without going through the
    // ones that already are.
    $pdo->exec('CREATE INDEX IF NOT EXISTS paste_reads_by_reader ON paste_reads (ip, at)');

    // Columns added after the first version. SQLite only allows ADD COLUMN
    // with a NULL default when a REFERENCES clause is involved, which is
    // what these all are.
    $existing = array_column($pdo->query('PRAGMA table_info(pastes)')->fetchAll(), 'name');
    $added = [
        'owner_id'   => 'INTEGER REFERENCES users(id) ON DELETE SET NULL',
        'gone'       => 'INTEGER',
        'gone_cause' => 'TEXT',
        // Null when reads are not counted, or for a single one: see claim_read().
        'reads_left' => 'INTEGER',
        // Null for a secret whose creator gave no proof of its link: see opens_link().
        'link_hash'  => 'TEXT',
        // Who is reading it, and until when they may ask again: see claim_burned().
        'reading_hash'  => 'TEXT',
        'reading_until' => 'INTEGER',
    ];
    foreach ($added as $column => $definition) {
        if (!in_array($column, $existing, true)) {
            $pdo->exec("ALTER TABLE pastes ADD COLUMN $column $definition");
        }
    }
    // Filled in once, from the payloads already there; api.php writes it
    // from then on.
    if (!in_array('pwd', $existing, true)) {
        $pdo->exec('ALTER TABLE pastes ADD COLUMN pwd INTEGER NOT NULL DEFAULT 0');
        $pdo->exec('UPDATE pastes SET pwd = 1 WHERE ' . $jsonBool('payload', '$.pwd') . ' = 1');
    }

    // What purge_expired() looks for, on every creation: secrets still alive
    // past their time, then ownerless ones. Without these it read the whole
    // table, ciphertexts included, since the date is stored after them.
    $pdo->exec('CREATE INDEX IF NOT EXISTS pastes_by_expiry ON pastes (gone, expires)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS pastes_orphans ON pastes (owner_id, expires)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS pastes_being_read ON pastes (reading_until)');

    // Everything the inventory lists, so that it never opens a row: the
    // ciphertext sits in the middle of it, and SQLite has to go through
    // that to reach the columns behind. Made anew, since an older one lists less.
    $pdo->exec('DROP INDEX IF EXISTS pastes_by_owner');
    $pdo->exec('CREATE INDEX pastes_by_owner
                    ON pastes (owner_id, created, id, burn, expires, gone, gone_cause, pwd, reads_left)');

    // What an account needs to be managed from the interface.
    $existing = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $added = [
        'disabled'       => 'INTEGER NOT NULL DEFAULT 0',
        'last_login'     => 'INTEGER',
        'invite_hash'    => 'TEXT',
        'invite_expires' => 'INTEGER',
        'invite_by'      => 'INTEGER',
        'session_epoch'  => 'INTEGER NOT NULL DEFAULT 0',
        'source'         => "TEXT NOT NULL DEFAULT 'local'",
        'external_id'    => 'TEXT',
        'verified'       => 'INTEGER',
        'left_at'        => 'INTEGER',
    ];
    foreach ($added as $column => $definition) {
        if (!in_array($column, $existing, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN $column $definition");
        }
    }
    // One account for one person of the directory, who is known by this and not
    // by a name: see src/company.php.
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS users_by_person ON users (source, external_id)');
    // An account that is alone is the operator's. With several, nothing here
    // says which one is: bin/user.php promote does.
    if (!in_array('is_admin', $existing, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_admin INTEGER NOT NULL DEFAULT 0');
        $pdo->exec('UPDATE users SET is_admin = 1 WHERE (SELECT COUNT(*) FROM users) = 1');
    }

    // Browsers that asked to stay signed in: see remember_login().
    $pdo->exec('CREATE TABLE IF NOT EXISTS remembered_logins (
        token_hash TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        fingerprint TEXT NOT NULL,
        expires INTEGER NOT NULL
    )');

    // What programs create secrets with: see create_token().
    $pdo->exec('CREATE TABLE IF NOT EXISTS api_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        token_hash TEXT NOT NULL UNIQUE,
        name TEXT NOT NULL,
        created INTEGER NOT NULL,
        expires INTEGER,
        last_used INTEGER
    )');

    // What lets us ask the provider about somebody again: see sso_again().
    $pdo->exec('CREATE TABLE IF NOT EXISTS sso_grants (
        user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
        refresh TEXT NOT NULL,
        asked INTEGER NOT NULL
    )');

    // Failed sign-ins, for as long as they count against anyone.
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        bucket TEXT NOT NULL,
        at INTEGER NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS login_attempts_by_bucket ON login_attempts (bucket)');

    // When a thing last happened: see milestone().
    $pdo->exec('CREATE TABLE IF NOT EXISTS milestones (
        name TEXT PRIMARY KEY,
        at INTEGER NOT NULL
    )');
};

return [
    'connect' => static function (array $db): PDO {
        $path = (string) ($db['path'] ?? '');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        // Some hosts let their customers read each other's files. An existing file
        // keeps the access it has.
        $before = umask(0077);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        umask($before);
        $pdo->exec('PRAGMA foreign_keys = ON');
        // What is erased is overwritten, however the library was built.
        $pdo->exec('PRAGMA secure_delete = ON');
        return $pdo;
    },

    'migrate' => static function (PDO $pdo) use ($migrate): void {
        // One migration at a time, and all of it or nothing: the first requests
        // after an update arrive together, and each would add the same column.
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // Whoever had to wait finds the work done: again, it would rebuild an
            // index by reading every secret, with everyone else kept waiting.
            if (!schema_ready($pdo)) {
                $migrate($pdo);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    },

    // SQLite compares by storage class, and an integer is *always* smaller
    // than a string: PDO binds parameters as text, so "COUNT(*) < ?" is true
    // whatever the count until the parameter is cast back to a number.
    'integer' => static fn (string $expression): string => "CAST($expression AS INTEGER)",

    // Every table has one, without asking for it.
    'sequence' => 'rowid',

    'version' => static fn (PDO $pdo): string
        => 'SQLite ' . $pdo->query('SELECT sqlite_version()')->fetchColumn(),

    'size' => static fn (PDO $pdo): ?int
        => (int) $pdo->query('PRAGMA page_count')->fetchColumn() * (int) $pdo->query('PRAGMA page_size')->fetchColumn(),

    'room' => static function (PDO $pdo): ?array {
        $file = (string) ($pdo->query('PRAGMA database_list')->fetch()['file'] ?? '');
        $free = $file !== '' && function_exists('disk_free_space') ? @disk_free_space(dirname($file)) : false;
        return $free === false ? null : [
            'disk' => (int) $free,
            'reusable' => (int) $pdo->query('PRAGMA freelist_count')->fetchColumn() * (int) $pdo->query('PRAGMA page_size')->fetchColumn(),
        ];
    },
];
