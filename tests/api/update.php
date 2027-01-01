<?php
// An older database, met by a newer version.
declare(strict_types=1);

group('Updating an instance that is already in use');

test('the first requests after an update migrate the database once, together, and lose nothing', function () use ($http, $token) {
    $id = $http->createSecret(['payload' => sealed_payload(['pwd' => 1, 'ct' => str_repeat('KEPT', 6)])], $token)->json()['id'];

    // Back to the previous version's schema. PostgreSQL came after every column
    // below: no database of its own ever lacked one.
    $engine = db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    $on = $engine === 'mysql' ? ' ON pastes' : '';
    if ($on !== '') {
        // The index its foreign key relied on before pastes_by_owner.
        db()->exec('CREATE INDEX pastes_owner ON pastes (owner_id)');
    }
    foreach ([$engine === 'mysql' ? 'pastes_of_owner' : 'pastes_by_owner', 'pastes_by_expiry', 'pastes_orphans'] as $index) {
        db()->exec("DROP INDEX $index$on");
    }
    if ($engine === 'mysql') {
        db()->exec('CREATE INDEX pastes_by_owner ON pastes (owner_id, created)');
    }
    db()->exec('ALTER TABLE pastes DROP COLUMN reads_left');
    if ($engine !== 'pgsql') {
        db()->exec('ALTER TABLE pastes DROP COLUMN pwd');
    }
    db()->exec('DROP TABLE login_attempts');
    db()->exec('DROP TABLE milestones');
    db()->exec('DROP TABLE remembered_logins');
    db()->exec('DROP TABLE api_tokens');
    $columns = ['is_admin', 'disabled', 'last_login', 'invite_hash', 'invite_expires', 'invite_by', 'session_epoch'];
    foreach ($engine === 'pgsql' ? [] : $columns as $column) {
        db()->exec("ALTER TABLE users DROP COLUMN $column");
    }
    assert_true(!schema_ready(db()), 'an older database');

    foreach ($http->parallelGet('/api.php?id=' . $id, 12) as $r) {
        assert_eq(200, $r['status'], 'every simultaneous request is served: ' . $r['body']);
        assert_contains('KEPT', $r['body'], 'with the secret intact');
    }
    assert_true(schema_ready(db()), 'the schema is up to date');
    $flag = db()->query('SELECT pwd FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(1, (int) $flag, 'and the password flag was recovered from the payload');
    $left = $http->createSecret(['max_reads' => 2], $token)->json()['id'];
    assert_eq(1, $http->get('/api.php?id=' . $left)->json()['left'], 'readings are counted from now on');
    assert_eq(200, $http->get('/admin.php')->status, 'the only account can administer the instance');
});
