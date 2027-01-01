<?php
// Who a secret belongs to, and what is recorded about its readers.
declare(strict_types=1);

group('Ownership and access log');

test('a secret belongs to whoever created it', function () use ($http, $token, $user) {
    $id = $http->createSecret([], $token)->json()['id'];
    $owner = db()->query('SELECT username FROM users u JOIN pastes p ON p.owner_id = u.id
                          WHERE p.id = ' . db()->quote($id))->fetchColumn();
    assert_eq($user, $owner, 'creator recorded');
});

test('reading a secret records the date, the address and the browser', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    $http->request('GET', '/api.php?id=' . $id, null, ['User-Agent' => 'SuiteDeTests/1.0']);

    $log = db()->query('SELECT * FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchAll();
    assert_eq(1, count($log), 'one access recorded');
    assert_eq('served', $log[0]['outcome'], 'payload served');
    assert_eq('SuiteDeTests/1.0', $log[0]['agent'], 'browser recorded');
    assert_true($log[0]['ip'] !== null && $log[0]['ip'] !== '', 'address recorded');
    assert_true(abs($log[0]['at'] - time()) < 60, 'date recorded');
});

test('the "meta" probe on a live secret is not an access and is not recorded', function () use ($http, $token) {
    // It precedes the burn-after-reading confirmation: counting it would report
    // a read to the creator for a secret nobody has seen.
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $http->get('/api.php?id=' . $id . '&meta=1');
    $count = db()->query('SELECT COUNT(*) FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn();
    assert_eq(0, (int) $count, 'probe left no trace');
});

test('the same probe on a spent secret is recorded, being all the reader gets to send', function () use ($http, $token) {
    // view.php probes before anything else: a reader arriving after the secret
    // is gone never reaches the payload request. Ignoring the probe here would
    // make late arrivals invisible — which is the very thing the log is for.
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $http->get('/api.php?id=' . $id);
    $http->request('GET', '/api.php?id=' . $id . '&meta=1', null, ['User-Agent' => 'ApercuDeLien/1.0']);

    $log = db()->query('SELECT outcome, agent FROM paste_reads WHERE paste_id = ' . db()->quote($id)
                       . ' ORDER BY at, id')->fetchAll();
    assert_eq(2, count($log), 'the read and the late probe');
    assert_eq('gone', $log[1]['outcome'], 'recorded as a link found empty');
    assert_eq('ApercuDeLien/1.0', $log[1]['agent'], 'and attributed');
});

test('replaying the link of a spent secret is recorded as such', function () use ($http, $token) {
    // This is how a creator finds out that a chat application preloaded their
    // link, or that somebody came back to it too late.
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $http->get('/api.php?id=' . $id);
    $http->request('GET', '/api.php?id=' . $id, null, ['User-Agent' => 'TropTard/1.0']);

    $log = db()->query('SELECT outcome, agent FROM paste_reads WHERE paste_id = ' . db()->quote($id)
                       . ' ORDER BY at, id')->fetchAll();
    assert_eq(2, count($log), 'both attempts recorded');
    assert_eq('served', $log[0]['outcome'], 'the first was served');
    assert_eq('gone', $log[1]['outcome'], 'the second found nothing');
    assert_eq('TropTard/1.0', $log[1]['agent'], 'and we know what asked for it');
});

test('nothing about the password outlives the secret, however it ends', function () use ($http, $token) {
    // The flag copies what the payload says in the clear, and has to go when
    // the payload does: a headstone tells dates and accesses, nothing else.
    $flag = static fn (string $id): int
        => (int) db()->query('SELECT pwd FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    $make = static fn (): array => $http->createSecret([
        'burn' => true,
        'payload' => sealed_payload(['pwd' => 1]),
    ], $token)->json();
    preg_match('/name="csrf" value="([^"]+)"/', $http->get('/secrets.php')->body, $m);

    foreach ([
        'read' => fn (array $d) => $http->get('/api.php?id=' . $d['id']),
        'deleted by its link' => fn (array $d) => $http->deleteByToken($d['id'], $d['delete_token']),
        'deleted from the inventory' => fn (array $d) => $http->post('/secrets.php', ['csrf' => $m[1], 'id' => $d['id'], 'action' => 'delete']),
        'expired' => function (array $d): void {
            db()->prepare('UPDATE pastes SET expires = 1 WHERE id = ?')->execute([$d['id']]);
            purge_expired();
        },
    ] as $how => $end) {
        $d = $make();
        assert_eq(1, $flag($d['id']), 'set while the secret lives');
        $end($d);
        assert_eq(0, $flag($d['id']), "wiped once $how");
    }
});

test('a burned secret leaves a headstone, not a hole', function () use ($http, $token) {
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $http->get('/api.php?id=' . $id);
    $row = db()->query('SELECT payload, gone, gone_cause FROM pastes WHERE id = ' . db()->quote($id))->fetch();
    assert_true($row !== false, 'the row survives its secret');
    assert_eq('', $row['payload'], 'ciphertext wiped');
    assert_eq('burned', $row['gone_cause'], 'destroyed by reading');
    assert_true(is_int($row['gone']), 'date of disappearance recorded');
});

test('deleting through the link leaves a headstone saying so', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    $http->deleteByToken($d['id'], $d['delete_token']);
    $row = db()->query('SELECT payload, gone_cause FROM pastes WHERE id = ' . db()->quote($d['id']))->fetch();
    assert_eq('', $row['payload'], 'ciphertext wiped');
    assert_eq('deleted', $row['gone_cause'], 'deleted, as opposed to read or expired');
});

test('a secret nobody owns is deleted outright, log and all', function () use ($http) {
    // Nothing would ever show it: keeping a headstone for an ownerless secret
    // would grow the table for no reader.
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute(['sansproprietaire0', '{"ct":"X"}', 1, 'h', time(), null]);
    assert_eq(200, $http->get('/api.php?id=sansproprietaire0')->status, 'read once');
    $left = db()->query("SELECT COUNT(*) FROM pastes WHERE id='sansproprietaire0'")->fetchColumn();
    assert_eq(0, (int) $left, 'row gone for good');
    $logged = db()->query("SELECT COUNT(*) FROM paste_reads WHERE paste_id='sansproprietaire0'")->fetchColumn();
    assert_eq(0, (int) $logged, 'nothing logged for a secret nobody can look at');
});

test('an identifier that never existed leaves no trace', function () use ($http) {
    $http->get('/api.php?id=' . str_repeat('q', 20));
    $logged = db()->query("SELECT COUNT(*) FROM paste_reads WHERE paste_id='" . str_repeat('q', 20) . "'")->fetchColumn();
    assert_eq(0, (int) $logged, 'no log line for a secret that never was');
});

test('a reader is forgotten after a while, but not the fact that the secret was read', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    $limit = config()['access_log_days'] * 86400;
    $seed = db()->prepare('INSERT INTO paste_reads (paste_id, at, outcome, ip, agent) VALUES (?, ?, ?, ?, ?)');
    $seed->execute([$id, time() - $limit - 60, 'served', '192.0.2.1', 'Old/1.0']);
    $seed->execute([$id, time() - $limit + 60, 'served', '192.0.2.2', 'Recent/1.0']);

    [$code, $output] = run_cli('purge.php');
    assert_eq(0, $code, "succeeds: $output");
    assert_contains('1 reader(s) forgotten', $output, 'only the older one');

    $log = db()->query('SELECT ip, agent, outcome FROM paste_reads WHERE paste_id = ' . db()->quote($id) . ' ORDER BY at')->fetchAll();
    assert_eq(['ip' => null, 'agent' => null, 'outcome' => 'served'], $log[0], 'the access remains, anonymous');
    assert_eq('192.0.2.2', $log[1]['ip'], 'a recent reader is still named');
});

test('the reading page tells the reader what is recorded about them', function () use ($http) {
    assert_contains('votre adresse IP', $http->get('/view.php?id=' . str_repeat('z', 16))->body, 'said before the secret is opened');
});

test('readers are kept for ever when no limit is set', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    $http->get('/api.php?id=' . $id);
    db()->exec('UPDATE paste_reads SET at = 1000 WHERE paste_id = ' . db()->quote($id));
    $reader = static fn (): ?string => db()->query('SELECT ip FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn();
    assert_eq(0, forget_readers(null), 'nobody forgotten');
    assert_true($reader() !== null, 'address kept');
    forget_readers(90);
    assert_eq(null, $reader(), 'forgotten once a limit is set');
});

test('whoever was signed in when authentication is turned off is nobody any more', function () use ($http) {
    with_instance(['STASHBIN_AUTH' => '0'], static function (string $base) use ($http): void {
        $hers = ['Cookie' => implode('; ', $http->cookies())];
        $page = (new Http($base))->request('GET', '/index.php', null, $hers)->body;
        assert_not_contains('account-menu', $page, 'no account menu');
        preg_match('/name="csrf-token" content="([^"]+)"/', $page, $m);
        $made = (new Http($base))->request('POST', '/api.php', json_encode(['payload' => sealed_payload()]), $hers + [
            'Content-Type' => 'application/json', 'X-CSRF-Token' => $m[1] ?? '',
        ]);
        $id = $made->json()['id'];
        assert_eq(null, db()->query('SELECT owner_id FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn(), 'no owner');
    });
});
