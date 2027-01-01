<?php
// Databases created by an earlier version.
declare(strict_types=1);

group('Schema migration — migrate_schema()');

// A database created before the inventory existed must gain what it lacks
// without losing what it holds: these run against a temporary file carrying the
// original schema, since the live database has already been migrated.
$legacy = static function (): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        pass_hash TEXT NOT NULL,
        created INTEGER NOT NULL
    )');
    $pdo->exec('CREATE TABLE pastes (
        id TEXT PRIMARY KEY,
        payload TEXT NOT NULL,
        burn INTEGER NOT NULL DEFAULT 0,
        delete_hash TEXT NOT NULL,
        created INTEGER NOT NULL,
        expires INTEGER
    )');
    return $pdo;
};

test('adds the missing columns to an older database', function () use ($legacy) {
    $pdo = $legacy();
    migrate_schema($pdo);
    $cols = array_column($pdo->query('PRAGMA table_info(pastes)')->fetchAll(), 'name');
    foreach (['owner_id', 'gone', 'gone_cause', 'pwd', 'reads_left', 'link_hash', 'reading_hash', 'reading_until'] as $col) {
        assert_true(in_array($col, $cols, true), "\"$col\" added");
    }
});

test('an older database is recognised as such until every column is there', function () use ($legacy) {
    foreach (['invite_by', 'session_epoch', 'is_admin'] as $column) {
        $pdo = $legacy();
        migrate_schema($pdo);
        assert_true(schema_ready($pdo), 'up to date');
        $pdo->exec("ALTER TABLE users DROP COLUMN $column");
        assert_true(!schema_ready($pdo), "without $column");
        migrate_schema($pdo);
        assert_true(schema_ready($pdo), "$column added");
    }
});

test('the version just before this one is recognised, and its index made complete', function () use ($legacy) {
    $pdo = $legacy();
    migrate_schema($pdo);
    $pdo->exec('DROP INDEX pastes_by_owner');
    $pdo->exec('ALTER TABLE pastes DROP COLUMN reads_left');
    $pdo->exec('ALTER TABLE pastes DROP COLUMN link_hash');
    $pdo->exec('CREATE INDEX pastes_by_owner ON pastes (owner_id, created, id, burn, expires, gone, gone_cause, pwd)');
    assert_true(!schema_ready($pdo), 'out of date');
    migrate_schema($pdo);
    assert_true(schema_ready($pdo), 'up to date');
    $plan = $pdo->query('EXPLAIN QUERY PLAN SELECT id, burn, created, expires, gone, gone_cause, pwd, reads_left FROM pastes WHERE owner_id = 1')->fetch();
    assert_contains('COVERING INDEX pastes_by_owner', $plan['detail'], 'the inventory still opens no row');
});

test('creates the access log an older database never had', function () use ($legacy) {
    $pdo = $legacy();
    migrate_schema($pdo);
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('paste_reads', $tables, true), 'paste_reads created');
});

test('the secrets already stored survive the migration', function () use ($legacy) {
    // The whole point: an instance in production migrates without losing the
    // links its users have already handed out.
    $pdo = $legacy();
    $pdo->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute(['vieux-secret', '{"ct":"INTACT"}', 1, 'empreinte', 1000, null]);

    migrate_schema($pdo);

    $row = $pdo->query("SELECT * FROM pastes WHERE id='vieux-secret'")->fetch();
    assert_eq('{"ct":"INTACT"}', $row['payload'], 'payload untouched');
    assert_eq(1, (int) $row['burn'], 'burn flag untouched');
    assert_eq(null, $row['owner_id'], 'no owner invented for it');
    assert_eq(null, $row['gone'], 'still considered live');
});

test('the password flag of the secrets already stored is read from their payload', function () use ($legacy) {
    $pdo = $legacy();
    $insert = $pdo->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created) VALUES (?, ?, 0, ?, 1000)');
    foreach (['number' => '{"pwd":1}', 'boolean' => '{"pwd":true}', 'without' => '{"pwd":0}', 'headstone' => ''] as $id => $payload) {
        $insert->execute([$id, $payload, 'h']);
    }
    migrate_schema($pdo);
    assert_eq(
        ['boolean' => 1, 'headstone' => 0, 'number' => 1, 'without' => 0],
        $pdo->query('SELECT id, pwd FROM pastes ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR),
        'both spellings understood, an empty payload survived'
    );
});

test('an up-to-date database is recognised, and an older one is not', function () use ($legacy) {
    $pdo = $legacy();
    assert_true(!schema_ready($pdo), 'the original schema needs migrating');
    migrate_schema($pdo);
    assert_true(schema_ready($pdo), 'and no longer does afterwards');
    assert_true(!schema_ready(new PDO('sqlite::memory:')), 'an empty database does too');
});

test('a migration that fails leaves the database as it was', function () use ($legacy) {
    $pdo = $legacy();
    // Something in the way of the last table: everything before it must go.
    $pdo->exec('CREATE VIEW login_attempts AS SELECT 1 AS x');
    assert_throws(fn () => migrate_schema($pdo), 'the failure is reported');
    $cols = array_column($pdo->query('PRAGMA table_info(pastes)')->fetchAll(), 'name');
    assert_eq(['id', 'payload', 'burn', 'delete_hash', 'created', 'expires'], $cols, 'no half-migrated table');
});

test('migrating a second time changes nothing', function () use ($legacy) {
    // Two requests can both find the schema out of date and queue up for it.
    $pdo = $legacy();
    migrate_schema($pdo);
    $before = $pdo->query('PRAGMA table_info(pastes)')->fetchAll();
    $pdo->exec('DROP INDEX pastes_by_owner');
    migrate_schema($pdo);
    assert_eq($before, $pdo->query('PRAGMA table_info(pastes)')->fetchAll(), 'schema unchanged');
    $made = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'pastes_by_owner'")->fetchColumn();
    assert_eq(0, (int) $made, 'and no index is built again, which reads every secret');
});

test('the only account of an older database becomes its administrator', function () use ($legacy) {
    $pdo = $legacy();
    $pdo->exec("INSERT INTO users (username, pass_hash, created) VALUES ('alone', 'h', 1)");
    migrate_schema($pdo);
    $row = $pdo->query('SELECT is_admin, disabled, last_login, invite_hash FROM users')->fetch();
    assert_eq(['is_admin' => 1, 'disabled' => 0, 'last_login' => null, 'invite_hash' => null], $row, 'promoted, open');

    // Not again on a later migration: that account may have been demoted since.
    $pdo->exec('UPDATE users SET is_admin = 0');
    migrate_schema($pdo);
    assert_eq(0, (int) $pdo->query('SELECT is_admin FROM users')->fetchColumn(), 'and only once');
});

test('a database missing only what the administration added is not taken for up to date', function () use ($legacy) {
    foreach (['ALTER TABLE users DROP COLUMN is_admin', 'DROP TABLE milestones', 'DROP TABLE remembered_logins', 'DROP TABLE api_tokens'] as $older) {
        $pdo = $legacy();
        migrate_schema($pdo);
        $pdo->exec($older);
        assert_true(!schema_ready($pdo), $older);
        migrate_schema($pdo);
        assert_true(schema_ready($pdo), 'migrated');
    }
});

test('with several accounts, none is promoted by guesswork', function () use ($legacy) {
    $pdo = $legacy();
    $pdo->exec("INSERT INTO users (username, pass_hash, created) VALUES ('one', 'h', 1), ('two', 'h', 2)");
    migrate_schema($pdo);
    assert_eq(0, (int) $pdo->query('SELECT SUM(is_admin) FROM users')->fetchColumn(), 'nobody');
});
