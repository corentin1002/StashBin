<?php
// MariaDB / MySQL driver. Both speak the same protocol and go through the same
// PDO driver, so "mariadb" in the configuration leads here too.
//
// See src/db/sqlite.php for what the array below is and what each key owes the
// rest of the code.
declare(strict_types=1);

// Everything is stored under a binary collation. The default one compares
// without regard to case, and identifiers here are case-sensitive: "aB3" and
// "Ab3" are two different secrets, and serving one for the other would hand a
// reader somebody else's ciphertext. The same goes for account names.
$table = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';

// JSON_EXTRACT() returns JSON, so a boolean comes back as the text "true"
// and never as 1. The payload is whatever its author sent — the browser
// writes 1 or 0, another client may well write true — and the server keeps
// it unchanged, so both spellings have to be read as what they mean.
//
// The guard is the same as SQLite's, for the same reason: a headstone's
// payload is the empty string, which is not JSON.
$jsonBool = static fn (string $column, string $path): string
    => "CASE WHEN JSON_VALID($column)
             THEN JSON_UNQUOTE(JSON_EXTRACT($column, '$path')) IN ('true', '1') END";

return [
    'connect' => static function (array $db): PDO {
        $dsn = ['charset=' . ($db['charset'] ?? 'utf8mb4')];
        // A socket and a host are mutually exclusive; the socket wins when it
        // is given, which is how a database on the same machine is reached.
        if (($db['socket'] ?? '') !== '') {
            $dsn[] = 'unix_socket=' . $db['socket'];
        } else {
            $dsn[] = 'host=' . ($db['host'] ?? '127.0.0.1');
            $dsn[] = 'port=' . (int) ($db['port'] ?? 3306);
        }
        $dsn[] = 'dbname=' . ($db['name'] ?? 'stashbin');

        $pdo = new PDO(
            'mysql:' . implode(';', $dsn),
            ($db['user'] ?? null) === '' ? null : ($db['user'] ?? null),
            ($db['pass'] ?? null) === '' ? null : ($db['pass'] ?? null),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Real prepared statements, not statements PDO interpolates
                // itself: interpolation quotes every parameter, and a quoted
                // "LIMIT ?" is a syntax error. The values also stay out of the
                // SQL entirely.
                PDO::ATTR_EMULATE_PREPARES => false,
                // api.php compares "expires" to time() without casting.
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]
        );

        // Not a preference: InnoDB's default level locks the gaps between the
        // rows a statement reads, and the access log is written by an
        // "INSERT … SELECT" that counts the very rows it is about to add to.
        // Two readers arriving together each hold a shared lock on the same
        // gap and each want to insert into it — a deadlock, reported to one of
        // them as a failure to read an auto-increment value. Twenty
        // simultaneous readers of a single-use secret produced it every time.
        //
        // Reading the latest committed state, statement by statement, is also
        // what SQLite does under WAL, and PostgreSQL by default: the engines behave alike.
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return $pdo;
    },

    // The database itself is not created here: that takes a privilege an
    // application has no business holding. Its tables are, on first use.
    //
    // A new table is created whole; what was added to a table afterwards also
    // goes through $index below, for the databases that already had it.
    'migrate' => static function (PDO $pdo) use ($table, $jsonBool): void {
        // One migration at a time: the first requests after an update arrive
        // together, and each would add the same column. DDL cannot be rolled
        // back here, so a lock by name stands in for a transaction. It goes
        // away with the connection if anything below fails.
        $locked = $pdo->query("SELECT GET_LOCK(CONCAT('stashbin:', DATABASE()), 30)")->fetchAll(PDO::FETCH_COLUMN);
        if ((int) ($locked[0] ?? 0) !== 1) {
            throw new RuntimeException('Another request is still updating the database schema.');
        }

        // MariaDB has "IF NOT EXISTS" for an index, MySQL does not: asking the
        // catalogue is what both understand.
        $index = static function (string $on, string $name, string $columns, string $kind = '') use ($pdo): void {
            $known = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics
                                     WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
            $known->execute([$on, $name]);
            if ((int) $known->fetchColumn() === 0) {
                $pdo->exec("CREATE $kind INDEX $name ON $on ($columns)");
            }
        };

        $drop = static function (string $on, string $name) use ($pdo): void {
            try {
                $pdo->exec("DROP INDEX $name ON $on");
            } catch (PDOException $e) {
                // Never there, or already gone: 1091.
                if (($e->errorInfo[1] ?? null) !== 1091) {
                    throw $e;
                }
            }
        };

        // The same for a column. Says whether it had to be added.
        $column = static function (string $on, string $name, string $definition) use ($pdo): bool {
            $known = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns
                                     WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
            $known->execute([$on, $name]);
            if ((int) $known->fetchColumn() !== 0) {
                return false;
            }
            $pdo->exec("ALTER TABLE $on ADD COLUMN $name $definition");
            return true;
        };

        $pdo->exec('CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            username VARCHAR(190) NOT NULL,
            pass_hash VARCHAR(255) NOT NULL,
            created BIGINT NOT NULL,
            is_admin TINYINT NOT NULL DEFAULT 0,
            disabled TINYINT NOT NULL DEFAULT 0,
            last_login BIGINT NULL,
            invite_hash CHAR(64) NULL,
            invite_expires BIGINT NULL,
            invite_by INT UNSIGNED NULL,
            session_epoch INT UNSIGNED NOT NULL DEFAULT 0,
            source VARCHAR(16) NOT NULL DEFAULT \'local\',
            external_id VARCHAR(190) NULL,
            verified BIGINT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY users_username (username)
        ) ' . $table);
        // "seq" is the insertion order, which SQLite hands out for free as
        // rowid: without it two secrets created in the same second — created is
        // in seconds — have no order at all in the inventory.
        //
        // A secret whose owner's account is deleted keeps working: the links
        // handed out are still valid, they simply stop appearing in anyone's
        // list.
        $pdo->exec('CREATE TABLE IF NOT EXISTS pastes (
            id VARCHAR(32) NOT NULL,
            seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            payload LONGTEXT NOT NULL,
            burn TINYINT NOT NULL DEFAULT 0,
            delete_hash VARCHAR(64) NOT NULL,
            created BIGINT NOT NULL,
            expires BIGINT NULL,
            owner_id INT UNSIGNED NULL,
            gone BIGINT NULL,
            gone_cause VARCHAR(32) NULL,
            pwd TINYINT NOT NULL DEFAULT 0,
            reads_left SMALLINT NULL,
            link_hash VARCHAR(64) NULL,
            reading_hash VARCHAR(64) NULL,
            reading_until BIGINT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY pastes_seq (seq),
            CONSTRAINT pastes_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE SET NULL
        ) ' . $table);
        // One row per access to a secret's payload. Deleting the secret for
        // good takes its log with it.
        $pdo->exec('CREATE TABLE IF NOT EXISTS paste_reads (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            paste_id VARCHAR(32) NOT NULL,
            at BIGINT NOT NULL,
            outcome VARCHAR(32) NOT NULL,
            ip VARCHAR(45) NULL,
            agent VARCHAR(200) NULL,
            PRIMARY KEY (id),
            KEY paste_reads_by_paste (paste_id, at),
            CONSTRAINT paste_reads_paste FOREIGN KEY (paste_id) REFERENCES pastes (id) ON DELETE CASCADE
        ) ' . $table);
        // Filled in once, from the payloads already there; api.php writes it
        // from then on.
        if ($column('pastes', 'pwd', 'TINYINT NOT NULL DEFAULT 0')) {
            $pdo->exec('UPDATE pastes SET pwd = 1 WHERE ' . $jsonBool('payload', '$.pwd') . ' = 1');
        }
        $column('pastes', 'reads_left', 'SMALLINT NULL');
        $column('pastes', 'link_hash', 'VARCHAR(64) NULL');
        $column('pastes', 'reading_hash', 'VARCHAR(64) NULL');
        $column('pastes', 'reading_until', 'BIGINT NULL');
        // In this order before the old one goes: the foreign key needs one of them.
        $index('pastes', 'pastes_of_owner', 'owner_id, created, seq, gone');
        $drop('pastes', 'pastes_by_owner');
        $index('paste_reads', 'paste_reads_by_reader', 'ip, at');

        // What purge_expired() looks for, on every creation: see sqlite.php.
        $index('pastes', 'pastes_by_expiry', 'gone, expires');
        $index('pastes', 'pastes_orphans', 'owner_id, expires');
        $index('pastes', 'pastes_being_read', 'reading_until');

        // What an account needs to be managed from the interface: see sqlite.php,
        // including for who becomes an administrator. The nested SELECT is there
        // because MySQL will not read the table it is updating.
        $column('users', 'disabled', 'TINYINT NOT NULL DEFAULT 0');
        $column('users', 'last_login', 'BIGINT NULL');
        $column('users', 'invite_hash', 'CHAR(64) NULL');
        $column('users', 'invite_expires', 'BIGINT NULL');
        $column('users', 'invite_by', 'INT UNSIGNED NULL');
        $column('users', 'session_epoch', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $column('users', 'source', "VARCHAR(16) NOT NULL DEFAULT 'local'");
        $column('users', 'external_id', 'VARCHAR(190) NULL');
        $column('users', 'verified', 'BIGINT NULL');
        $column('users', 'left_at', 'BIGINT NULL');
        $index('users', 'users_by_person', 'source, external_id', 'UNIQUE');
        if ($column('users', 'is_admin', 'TINYINT NOT NULL DEFAULT 0')) {
            $pdo->exec('UPDATE users SET is_admin = 1
                         WHERE (SELECT total FROM (SELECT COUNT(*) AS total FROM users) AS counted) = 1');
        }

        // Browsers that asked to stay signed in: see remember_login().
        $pdo->exec('CREATE TABLE IF NOT EXISTS remembered_logins (
            token_hash CHAR(64) NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            expires BIGINT NOT NULL,
            PRIMARY KEY (token_hash),
            CONSTRAINT remembered_logins_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ' . $table);

        // What programs create secrets with: see create_token().
        $pdo->exec('CREATE TABLE IF NOT EXISTS api_tokens (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            name VARCHAR(190) NOT NULL,
            created BIGINT NOT NULL,
            expires BIGINT NULL,
            last_used BIGINT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY api_tokens_hash (token_hash),
            CONSTRAINT api_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ' . $table);

        // What lets us ask the provider about somebody again: see sso_again().
        $pdo->exec('CREATE TABLE IF NOT EXISTS sso_grants (
            user_id INT UNSIGNED NOT NULL,
            refresh TEXT NOT NULL,
            asked BIGINT NOT NULL,
            PRIMARY KEY (user_id),
            CONSTRAINT sso_grants_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ' . $table);

        // Failed sign-ins, for as long as they count against anyone.
        $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            bucket CHAR(64) NOT NULL,
            at BIGINT NOT NULL,
            PRIMARY KEY (id),
            KEY login_attempts_by_bucket (bucket)
        ) ' . $table);

        // When a thing last happened: see milestone().
        $pdo->exec('CREATE TABLE IF NOT EXISTS milestones (
            name VARCHAR(32) NOT NULL,
            at BIGINT NOT NULL,
            PRIMARY KEY (name)
        ) ' . $table);

        $pdo->query("SELECT RELEASE_LOCK(CONCAT('stashbin:', DATABASE()))")->fetchAll();
    },

    'integer' => static fn (string $expression): string => "CAST($expression AS SIGNED)",

    'sequence' => 'seq',

    'version' => static function (PDO $pdo): string {
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        return stripos($version, 'mariadb') === false ? "MySQL $version" : "MariaDB $version";
    },

    'size' => static function (PDO $pdo): ?int {
        $size = $pdo->query('SELECT SUM(data_length + index_length) FROM information_schema.tables
                              WHERE table_schema = DATABASE()')->fetchColumn();
        return $size === null ? null : (int) $size;
    },

    // Only its own server can tell.
    'room' => static fn (PDO $pdo): ?array => null,
];
