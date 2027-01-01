<?php
// src/database.php, and the engines of src/db/.
declare(strict_types=1);

group('Choosing an engine — db_settings() / load_db_driver()');

// The setting used to be a path and nothing else. It still may be: an instance
// happy with SQLite must never have to learn the array form.
test('a bare path means SQLite and that file', function () {
    $db = db_settings('/var/lib/stashbin/base.sqlite');
    assert_eq('sqlite', $db['driver'], 'SQLite unless told otherwise');
    assert_eq('/var/lib/stashbin/base.sqlite', $db['path'], 'the path is kept');
});

test('an array says which engine, and keeps the connection details', function () {
    $db = db_settings(['driver' => 'MariaDB', 'host' => 'db.internal', 'name' => 'stashbin']);
    assert_eq('mariadb', $db['driver'], 'the name is compared in lower case');
    assert_eq('db.internal', $db['host'], 'host kept');
    assert_eq('stashbin', $db['name'], 'database name kept');
});

test('an array without a driver is SQLite too', function () {
    assert_eq('sqlite', db_settings(['path' => '/tmp/x.sqlite'])['driver'], 'the default holds');
});

test('normalising twice changes nothing', function () {
    // db_settings() is applied wherever the setting is read, and env_overrides()
    // applies it again on top of what config.php holds.
    $once = db_settings('/tmp/x.sqlite');
    assert_eq($once, db_settings($once), 'stable');
});

test('every file in src/db/ is an engine on offer', function () {
    $drivers = available_db_drivers();
    assert_true(in_array('sqlite', $drivers, true), 'SQLite present');
    assert_true(in_array('mysql', $drivers, true), 'MySQL present');
    assert_true(in_array('pgsql', $drivers, true), 'PostgreSQL present');
});

test('"mariadb" and "mysql" lead to the same driver', function () {
    // One protocol, one PDO driver, one dialect: two files would drift apart.
    assert_eq('mysql', db_driver_file('mariadb'), 'MariaDB is served by the MySQL driver');
    assert_eq(
        load_db_driver('mysql')['sequence'],
        load_db_driver('mariadb')['sequence'],
        'the same file either way'
    );
});

test('PostgreSQL goes by the names people give it', function () {
    foreach (['postgresql', 'postgres', 'pgsql'] as $name) {
        assert_eq('pgsql', db_driver_file($name), $name);
    }
});

test('a row already there is told from any other failure, on every engine', function () {
    $refused = static function (string $state): PDOException {
        $e = new PDOException('refused');
        (new ReflectionProperty(Exception::class, 'code'))->setValue($e, $state);
        return $e;
    };
    assert_true(is_duplicate($refused('23000')), 'SQLite and MariaDB');
    assert_true(is_duplicate($refused('23505')), 'PostgreSQL');
    assert_true(!is_duplicate($refused('23503')), 'a missing account is something else');
    assert_true(!is_duplicate($refused('HY000')), 'and so is a database that is down');
});

test('a transaction the engine cancelled is played again, any other failure is not', function () {
    $refused = static function (string $state, ?int $own = null): PDOException {
        $e = new PDOException('refused');
        (new ReflectionProperty(Exception::class, 'code'))->setValue($e, $state);
        $e->errorInfo = [$state, $own, 'refused'];
        return $e;
    };
    $count = static fn (): int => (int) db()->query("SELECT COUNT(*) FROM milestones WHERE name LIKE 'try-%'")->fetchColumn();
    foreach (['40001' => null, '40P01' => null, 'HY000' => 1020] as $state => $own) {
        $tries = 0;
        atomically(static function () use (&$tries, $refused, $state, $own): void {
            db()->prepare('INSERT INTO milestones (name, at) VALUES (?, 1)')->execute(['try-' . ++$tries]);
            if ($tries < 3) {
                throw $refused((string) $state, $own);
            }
        });
        assert_eq([3, 1], [$tries, $count()], "$state: played again, and what the cancelled ones wrote is gone");
        db()->exec("DELETE FROM milestones WHERE name LIKE 'try-%'");
    }
    $tries = 0;
    assert_throws(static function () use (&$tries, $refused): void {
        atomically(static function () use (&$tries, $refused): void {
            db()->prepare('INSERT INTO milestones (name, at) VALUES (?, 1)')->execute(['try-' . ++$tries]);
            throw $refused('HY000');
        });
    }, 'the failure is passed on');
    assert_eq([1, 0], [$tries, $count()], 'once, and nothing is left half done');
});

test('an unknown engine stops everything rather than starting without storage', function () {
    assert_throws(fn () => load_db_driver('oracle'), 'an engine with no file is refused');
    // The name becomes a file path: a traversal must not find its way there.
    assert_throws(fn () => load_db_driver('../config'), 'a path is not an engine name');
});

test('each driver offers what the queries ask of it', function () {
    foreach (available_db_drivers() as $name) {
        $driver = load_db_driver($name);
        foreach (['connect', 'migrate', 'integer', 'sequence'] as $key) {
            assert_true(array_key_exists($key, $driver), "$name: \"$key\"");
        }
        assert_true($driver['sequence'] !== '', "$name: an insertion order to break a date tie");
    }
});

test('the SQL fragments name the column they are given', function () {
    // They are interpolated into a query, not bound to it: what they are handed
    // has to come out whole, and nothing else has any business reaching them.
    assert_contains('?', sql('integer', '?'), 'the placeholder survives the cast');
    assert_eq('rowid', sql('sequence'), 'SQLite orders by rowid');
});

test('the connection details travel through the environment', function () {
    // config.php is mounted read-only in a container: without these variables
    // there would be no way to point an instance at a database server.
    $file = ['db' => '/data/stashbin.sqlite'];
    try {
        putenv('STASHBIN_DB_DRIVER=mariadb');
        putenv('STASHBIN_DB_HOST=db.internal');
        putenv('STASHBIN_DB_PORT=3307');
        putenv('STASHBIN_DB_NAME=secrets');
        putenv('STASHBIN_DB_USER=stashbin');
        putenv('STASHBIN_DB_PASS=hunter2');
        $db = env_overrides($file)['db'];
        assert_eq('mariadb', $db['driver'], 'engine named by the environment');
        assert_eq('db.internal', $db['host'], 'host');
        assert_eq('3307', $db['port'], 'port');
        assert_eq('secrets', $db['name'], 'database name');
        assert_eq('stashbin', $db['user'], 'account');
        assert_eq('hunter2', $db['pass'], 'password');
        // A container image sets STASHBIN_DB whatever the engine: the path is
        // still taken, and simply means nothing to an engine that reads no
        // file. What it must never do is drag the instance back onto SQLite.
        assert_eq(getenv('STASHBIN_DB'), $db['path'], 'the path is kept, and left unused');
    } finally {
        foreach (['DRIVER', 'HOST', 'PORT', 'NAME', 'USER', 'PASS'] as $detail) {
            putenv("STASHBIN_DB_$detail");
        }
    }
});

// ---------------------------------------------------------------------------
group('Database — db()');

test('creates the expected schema', function () {
    $tables = db()->query(
        "SELECT name FROM sqlite_master WHERE type='table' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('users', $tables, true), 'users table created');
    assert_true(in_array('pastes', $tables, true), 'pastes table created');
});

test('the pastes table carries the expected columns', function () {
    $cols = array_column(db()->query('PRAGMA table_info(pastes)')->fetchAll(), 'name');
    $expected = ['id', 'payload', 'burn', 'delete_hash', 'created', 'expires', 'owner_id', 'gone', 'gone_cause', 'pwd', 'reads_left'];
    foreach ($expected as $col) {
        assert_true(in_array($col, $cols, true), "\"$col\" column");
    }
});

test('the access log has its own table and index', function () {
    $cols = array_column(db()->query('PRAGMA table_info(paste_reads)')->fetchAll(), 'name');
    foreach (['paste_id', 'at', 'outcome', 'ip', 'agent'] as $col) {
        assert_true(in_array($col, $cols, true), "\"$col\" column");
    }
    $indexes = db()->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('paste_reads_by_paste', $indexes, true), 'log indexed by secret');
});

test('turns on the WAL journal and foreign keys', function () {
    assert_eq('wal', strtolower((string) db()->query('PRAGMA journal_mode')->fetchColumn()), 'WAL journal');
    assert_eq(1, (int) db()->query('PRAGMA foreign_keys')->fetchColumn(), 'foreign keys on');
});

test('enforces username uniqueness', function () {
    db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
        ->execute(['doublon', 'x', time()]);
    assert_throws(
        fn () => db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
                     ->execute(['doublon', 'y', time()]),
        'a second account with the same name is refused'
    );
});

test('returns native integers, not strings', function () {
    // Since PHP 8.1, PDO_SQLite returns native types: api.php compares
    // "expires" to time() without casting, and depends on it.
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute(['typecheck', '{}', 0, 'h', 1000, 2000]);
    $row = db()->query("SELECT created, expires FROM pastes WHERE id='typecheck'")->fetch();
    assert_true(is_int($row['created']), 'created is an integer');
    assert_true(is_int($row['expires']), 'expires is an integer');
});

test('the database created by SQLite is closed to the other accounts of the machine', function () {
    $file = sys_get_temp_dir() . '/stashbin-mode-' . getmypid() . '.sqlite';
    $pdo = load_db_driver('sqlite')['connect'](['path' => $file]);
    $pdo->exec('CREATE TABLE t (x)');
    $modes = array_map(static fn (string $f): string => decoct(fileperms($f) & 0777), glob("$file*"));
    unset($pdo);
    array_map('unlink', glob("$file*"));
    assert_eq(['600'], array_values(array_unique($modes)), 'and the files beside it');
});

test('a write that found no room is told from any other failure', function () {
    $failed = static function (string $state, int $code): PDOException {
        $e = new PDOException('x');
        $e->errorInfo = [$state, $code, 'x'];
        return $e;
    };
    assert_eq([true, true, true, false], array_map('is_storage_full', [$failed('HY000', 13), $failed('HY000', 1114), $failed('53100', 7), $failed('HY000', 8)]), 'each engine');
});

test('what SQLite erases does not stay in its file', function () {
    assert_eq(1, (int) db()->query('PRAGMA secure_delete')->fetchColumn(), 'asked for, not left to the distribution');
});
