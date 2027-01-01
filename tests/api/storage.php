<?php
// What is written to the database.
declare(strict_types=1);

group('Storage — whichever engine the instance runs on');

// This suite is played against every engine on offer, and the tests below are the
// ones that say which of them answered: everything after them is written once
// and has to hold on all.
test('the configured engine is the one being talked to', function () {
    $configured = db_driver_file(db_settings(config()['db'])['driver']);
    assert_eq($configured, db()->getAttribute(PDO::ATTR_DRIVER_NAME), 'PDO driver in use');
});

test('the schema is created on first use', function () {
    // Portable on purpose: a query that fails on a missing table or a missing
    // column says more here than any engine's own catalogue would.
    foreach (['users', 'pastes', 'paste_reads', 'login_attempts'] as $table) {
        assert_true(
            (int) db()->query("SELECT COUNT(*) FROM $table")->fetchColumn() >= 0,
            "\"$table\" table present"
        );
    }
    assert_eq(11, db()->query('SELECT id, payload, burn, delete_hash, created, expires, owner_id,
                                     gone, gone_cause, pwd, reads_left FROM pastes LIMIT 1')->columnCount(),
        'every column of a secret');
    assert_eq(6, db()->query('SELECT id, paste_id, at, outcome, ip, agent
                                FROM paste_reads LIMIT 1')->columnCount(),
        'every column of an access');
});

test('a secret comes back with the types the code compares without casting', function () use ($http, $token) {
    $id = $http->createSecret(['expire' => '1h', 'max_reads' => 3], $token)->json()['id'];
    $stmt = db()->prepare('SELECT created, expires, burn, reads_left FROM pastes WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    assert_true(is_int($row['created']), 'created is an integer');
    assert_true(is_int($row['reads_left']), 'and so are the readings left');
    assert_true(is_int($row['expires']), 'expires is an integer, which api.php compares to time()');
});

test('two identifiers differing only in case are two different secrets', function () {
    // A case-insensitive collation would serve one reader another's ciphertext:
    // identifiers are base64url, where "aB" and "Ab" have nothing to do with
    // each other.
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute(['CaseSensitive0', '{"ct":"UPPER"}', 0, 'h', time(), null]);
    $stmt = db()->prepare('SELECT payload FROM pastes WHERE id = ?');
    $stmt->execute(['casesensitive0']);
    assert_eq(false, $stmt->fetchColumn(), 'the lowercase identifier matches nothing');
    db()->prepare('DELETE FROM pastes WHERE id = ?')->execute(['CaseSensitive0']);
});

test('with too little room left, nothing is created, and everything else goes on', function () use ($http, $token, $user, $pass) {
    if (storage_room() === null) {
        return; // A database server: its disk is not ours to measure.
    }
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $ini = sys_get_temp_dir() . '/stashbin-ini-' . getmypid();
    mkdir($ini);
    file_put_contents("$ini/size.ini", "post_max_size = 0\n");
    try {
        // Room for three of the largest secrets is asked for: no disk has that.
        with_instance(['STASHBIN_MAX_SIZE' => '900000G', 'PHP_INI_SCAN_DIR' => ":$ini"], static function (string $at) use ($id, $user, $pass): void {
            $person = new Http($at);
            $token = $person->login($user, $pass);
            $res = $person->createSecret([], $token);
            assert_eq([507, 'storage_full'], [$res->status, $res->json()['code']], 'refused');
            assert_contains('plus de place', $res->json()['error'], 'for the right reason');
            assert_eq(200, $person->get("/api.php?id=$id")->status, 'a single-use secret still opens');
            assert_matches('/data-check="space" data-level="error"/', $person->get('/admin.php')->body, 'and the administrator is told');
        });
    } finally {
        unlink("$ini/size.ini");
        rmdir($ini);
    }
});

test('the command line says who takes the room', function () use ($http, $token, $user) {
    $http->createSecret([], $token);
    assert_matches('/^' . preg_quote($user, '/') . ' +[\d.]+ [KM]?i?B +\d+ secret/m', run_cli('user.php', ['space'])[1], 'by account');
});

test('counting and listing one\'s secrets does not read those of everybody', function () {
    if (!in_array(db_settings(config()['db'])['driver'], ['mysql', 'mariadb'], true)) {
        return; // Each engine tells in its own way: tests/unit/pastes.php asks SQLite.
    }
    $names = db()->query("SELECT DISTINCT index_name AS name FROM information_schema.statistics
                           WHERE table_schema = DATABASE() AND table_name = 'pastes'")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq([true, false], [in_array('pastes_of_owner', $names, true), in_array('pastes_by_owner', $names, true)], 'the new index, and not the old one');
    $plan = db()->query('EXPLAIN SELECT COUNT(*) FROM pastes WHERE owner_id = 1 AND gone IS NULL')->fetch();
    assert_contains('Using index', (string) $plan['Extra'], 'counted without opening a secret');
    $plan = db()->query('EXPLAIN SELECT id FROM pastes FORCE INDEX (pastes_of_owner) WHERE owner_id = 1 ORDER BY created DESC, seq DESC LIMIT 50')->fetch();
    assert_not_contains('filesort', (string) $plan['Extra'], 'listed in the order of the index');
});
