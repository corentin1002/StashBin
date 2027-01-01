<?php
// GET api.php, and the secrets that can only be read once.
declare(strict_types=1);

group('Reading');

test('a malformed identifier is refused (400)', function () use ($http) {
    // The filter is /^[A-Za-z0-9_-]{8,32}$/: too short, too long, or containing
    // a character outside the base64url alphabet.
    foreach (['!!', 'short', str_repeat('a', 33), '../../etc/passwd', 'ab cd efg', ''] as $bad) {
        $res = $http->get('/api.php?id=' . urlencode($bad));
        assert_eq(400, $res->status, "identifier \"$bad\" rejected");
    }
});

test('an identifier sent as an array is malformed, not a crash (400)', function () use ($http) {
    foreach (['id[]=x', 'id[a][b]=x'] as $query) {
        $res = $http->get('/api.php?' . $query);
        assert_eq(400, $res->status, "\"$query\" rejected");
        assert_eq('invalid_id', $res->json()['code'], 'like any other malformed identifier');
    }
});

test('a well-formed but unknown identifier returns 404, not 400', function () use ($http) {
    $res = $http->get('/api.php?id=' . str_repeat('z', 16));
    assert_eq(404, $res->status, 'secret not found');
    assert_eq('not_found', $res->json()['code'], 'stable code, independent of the language');
});

test('reading back returns the payload unchanged', function () use ($http, $token) {
    $payload = ['v' => 1, 'iv' => 'SVYxMjM', 'salt' => 'U0VMMTIz', 'iter' => 310000, 'pwd' => 0, 'ct' => 'Q0lQSEVSVEVYVA'];
    $id = $http->createSecret(['payload' => $payload], $token)->json()['id'];
    $got = $http->get('/api.php?id=' . $id)->json();
    assert_eq($payload, $got['payload'], 'payload identical to what was sent');
    assert_eq(false, $got['burn'], 'burn flag false');
});

test('a page that cannot read a secret is told so before it is destroyed', function () use ($http, $token) {
    $payload = ['v' => 3, 'iv' => str_repeat('A', 16), 'salt' => str_repeat('B', 22), 'iter' => 600000, 'pwd' => 0, 'ct' => str_repeat('C', 28)];
    $id = $http->createSecret(['payload' => $payload, 'burn' => true], $token)->json()['id'];
    foreach (['', '&v=1', '&v=2', '&v[]=3'] as $version) {
        $res = $http->get("/api.php?id=$id$version");
        assert_eq(409, $res->status, "refused with \"$version\"");
        assert_eq('outdated_page', $res->json()['code'], 'stable code');
    }
    $reads = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn();
    assert_eq(0, $reads(), 'which is not a reading');
    assert_eq($payload, $http->get("/api.php?id=$id&v=3")->json()['payload'], 'it is still there for one that can');
    assert_eq(1, $reads(), 'recorded this time');

    $before = $http->createSecret(['payload' => ['v' => 2] + $payload], $token)->json()['id'];
    assert_eq([409, 200, 200], array_map(static fn (string $v): int => $http->get("/api.php?id=$before$v")->status, ['', '&v=2', '&v=3']), 'the format before asks for no more than it needs');

    $counted = $http->createSecret(['payload' => $payload, 'max_reads' => 2], $token)->json()['id'];
    assert_eq(409, $http->get("/api.php?id=$counted")->status, 'refused as well with a number of reads');
    assert_eq(1, $http->get("/api.php?id=$counted&v=3")->json()['left'], 'none of which was spent on it');
    assert_eq(404, $http->get("/api.php?id=$id&v=3")->status, 'once');
});

test('without the whole link, a secret is neither read nor used up', function () use ($http, $token) {
    $right = ['X-Link-Proof' => link_proof('the key of the link')];
    $ask = static fn (string $query, array $headers = []): Response => $http->request('GET', "/api.php?$query", null, $headers);
    foreach ([['burn' => true], ['max_reads' => 1], ['max_reads' => 2], []] as $limits) {
        $id = $http->createSecret(['link_proof' => $right['X-Link-Proof']] + $limits, $token)->json()['id'];
        foreach (["id=$id&v=3", "id=$id&meta=1"] as $query) {
            $res = $ask($query, ['X-Link-Proof' => link_proof('another key')]);
            assert_eq([403, 'wrong_link'], [$res->status, $res->json()['code']], 'a damaged key');
        }
        // A page from before the update, or somebody who found the identifier.
        $res = $ask("id=$id&v=3");
        assert_eq([409, 'outdated_page'], [$res->status, $res->json()['code']], 'no proof at all');
        assert_eq(200, $ask("id=$id&meta=1")->status, 'which page then learns it has to be loaded again');
        $row = find_paste($id);
        assert_eq([null, $limits === ['max_reads' => 2] ? 2 : null], [$row['gone'], $row['reads_left']], 'nothing was used up');
        assert_eq(0, (int) db()->query('SELECT COUNT(*) FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn(), 'nor noted as a reading');
        assert_eq(200, $ask("id=$id&v=3", $right)->status, 'the right link opens it');
    }
});

test('a proof that is not one is refused, and the server keeps only its hash', function () use ($http, $token) {
    $proof = link_proof('some key');
    foreach (['', "$proof=", substr($proof, 1), 12, [$proof], "$proof\n"] as $wrong) {
        $res = $http->createSecret(['link_proof' => $wrong], $token);
        assert_eq(400, $res->status, json_encode($wrong));
        assert_contains('link_proof', $res->json()['error'], 'named');
    }
    $id = $http->createSecret(['link_proof' => $proof], $token)->json()['id'];
    assert_eq(hash('sha256', $proof), find_paste($id)['link_hash'], 'hashed, like the token that deletes it');
    assert_not_contains($proof, json_encode(find_paste($id)), 'and nowhere as it came');
});

test('reading requires no session', function () use ($http, $token, $base) {
    $id = $http->createSecret([], $token)->json()['id'];
    $anon = new Http($base);
    assert_eq(200, $anon->get('/api.php?id=' . $id)->status, 'public reading');
});

test('an expired secret returns 404 and its ciphertext is wiped on the spot', function () use ($http, $token) {
    // The row itself stays: it belongs to an account, whose list has to be able
    // to say the secret expired rather than let it vanish without a word.
    $id = $http->createSecret(['expire' => '1h'], $token)->json()['id'];
    db()->prepare('UPDATE pastes SET expires = ? WHERE id = ?')->execute([time() - 1, $id]);
    assert_eq(404, $http->get('/api.php?id=' . $id)->status, 'expired secret unreachable');
    $row = db()->query('SELECT payload, gone_cause FROM pastes WHERE id = ' . db()->quote($id))->fetch();
    assert_eq('', $row['payload'], 'ciphertext wiped without waiting for the next purge');
    assert_eq('expired', $row['gone_cause'], 'cause recorded');
});

test('creating a secret purges the remaining expired ones', function () use ($http, $token) {
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute(['purgeparapi00000', '{}', 0, 'h', time() - 100, time() - 50]);
    $http->createSecret([], $token);
    $left = db()->query("SELECT COUNT(*) FROM pastes WHERE id = 'purgeparapi00000'")->fetchColumn();
    assert_eq(0, (int) $left, 'purge triggered on creation');
});

test('bin/purge.php wipes expired secrets with nobody visiting', function () use ($http, $token) {
    $expired = $http->createSecret(['expire' => '1h'], $token)->json()['id'];
    $alive = $http->createSecret(['expire' => '1h'], $token)->json()['id'];
    db()->prepare('UPDATE pastes SET expires = ? WHERE id = ?')->execute([time() - 1, $expired]);

    [$code, $output] = run_cli('purge.php');
    assert_eq(0, $code, "succeeds: $output");
    assert_contains('1 expired secret(s) wiped', $output, 'and says what it did');

    $row = static fn (string $id) => db()->query('SELECT payload, gone_cause FROM pastes WHERE id = ' . db()->quote($id))->fetch();
    assert_eq('', $row($expired)['payload'], 'ciphertext wiped');
    assert_eq('expired', $row($expired)['gone_cause'], 'cause recorded');
    assert_true($row($alive)['payload'] !== '', 'a live secret is left alone');
});

test('a purge that cannot reach the database fails, and says so', function () {
    // Cron only looks at the exit code.
    [$code, $output] = run_cli('purge.php', [], '', [
        'STASHBIN_DB_DRIVER' => 'sqlite', 'STASHBIN_DB' => '/proc/nowhere/base.sqlite',
    ]);
    assert_true($code !== 0, 'the exit code reports the failure');
    assert_contains('StashBin: ', $output, 'with the reason');
    assert_not_contains('internal_error', $output, 'not the answer meant for a browser');
});

// ---------------------------------------------------------------------------
group('Burn after reading');

test('a read-once secret disappears after its first read', function () use ($http, $token) {
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $first = $http->get('/api.php?id=' . $id);
    assert_eq(200, $first->status, 'first read served');
    assert_eq(true, $first->json()['burn'], 'burn flag passed on');
    assert_eq(404, $http->get('/api.php?id=' . $id)->status, 'second read impossible');
});

test('the "meta" probe does not consume the secret', function () use ($http, $token) {
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $meta = $http->get('/api.php?id=' . $id . '&meta=1');
    assert_eq(200, $meta->status, 'probe served');
    assert_eq(['burn' => true, 'pwd' => false], $meta->json(), 'burn announced, and that no password is needed');
    assert_eq(200, $http->get('/api.php?id=' . $id)->status, 'secret still readable after the probe');
});

test('an ordinary secret survives several reads', function () use ($http, $token) {
    $id = $http->createSecret(['burn' => false], $token)->json()['id'];
    for ($i = 0; $i < 3; $i++) {
        assert_eq(200, $http->get('/api.php?id=' . $id)->status, 'read ' . ($i + 1));
    }
});

test('a secret with a number of reads counts them down, then disappears', function () use ($http, $token, $base) {
    $id = $http->createSecret(['max_reads' => 3], $token)->json()['id'];
    $reader = new Http($base);
    $meta = static fn (): array => $reader->get("/api.php?id=$id&meta=1")->json();
    assert_eq(['burn' => false, 'pwd' => false, 'left' => 3], $meta(), 'announced');
    assert_eq(['burn' => false, 'pwd' => false, 'left' => 3], $meta(), 'and asking takes none');
    foreach ([2, 1] as $left) {
        $read = $reader->get("/api.php?id=$id")->json();
        assert_eq([false, $left], [$read['burn'], $read['left']], "$left left");
    }
    assert_eq(['burn' => true, 'pwd' => false, 'left' => 1], $meta(), 'the last one is announced as such');
    $read = $reader->get("/api.php?id=$id")->json();
    assert_eq([true, 0], [$read['burn'], $read['left']], 'and destroys it');
    assert_true(isset($read['payload']['ct']), 'in exchange for the secret');
    assert_eq(404, $reader->get("/api.php?id=$id")->status, 'nothing after that');
    $row = db()->query('SELECT payload, gone_cause FROM pastes WHERE id = ' . db()->quote($id))->fetch();
    assert_eq(['', 'burned'], [$row['payload'], $row['gone_cause']], 'the ciphertext is wiped');
});

test('a secret with three reads is served to exactly three of twenty simultaneous readers', function () use ($http, $token) {
    $marker = 'VFJPSVNMRUNURVVSUw';
    foreach (range(1, 3) as $round) {
        $id = $http->createSecret(['max_reads' => 3, 'payload' => [
            'v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 310000, 'pwd' => 0, 'ct' => $marker,
        ]], $token)->json()['id'];
        $responses = $http->parallelGet('/api.php?id=' . $id, 20);
        $served = array_filter($responses, static fn (array $r): bool => str_contains($r['body'], $marker));
        $left = array_map(static fn (array $r): int => json_decode($r['body'], true)['left'], $served);
        sort($left);
        assert_eq([0, 1, 2], $left, "three readers, each told what is left, round $round");
        assert_eq(17, count(array_filter($responses, static fn (array $r): bool => $r['status'] === 404)), 'the others find nothing');
    }
});

test('a number of reads that makes no sense is refused (400)', function () use ($http, $token) {
    foreach ([0, -1, 101, '3', 1.5, true, [], PHP_INT_MAX] as $value) {
        $res = $http->createSecret(['max_reads' => $value], $token);
        assert_eq([400, 'bad_reads'], [$res->status, $res->json()['code']], json_encode($value));
    }
    assert_eq(400, $http->createSecret(['burn' => true, 'max_reads' => 2], $token)->status, 'nor two answers at once');
});

test('a browser with an unreadable name does not cost the secret', function () use ($http, $token) {
    // The log is written after the secret is claimed: failing there destroyed
    // it without anybody having seen it.
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $res = $http->request('GET', '/api.php?id=' . $id, null, ['User-Agent' => "Odd\xff\xfe" . str_repeat('é', 300)]);
    assert_eq(200, $res->status, 'served all the same');
    $agent = db()->query('SELECT agent FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn();
    assert_contains('Odd??', (string) $agent, 'and logged as best it can be');
});

test('a log that cannot be written does not cost the secret', function () use ($http, $token) {
    // By then it is already destroyed: an error would be the only copy lost.
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    db()->exec('ALTER TABLE paste_reads RENAME TO paste_reads_away');
    try {
        $res = $http->get("/api.php?id=$id");
    } finally {
        db()->exec('ALTER TABLE paste_reads_away RENAME TO paste_reads');
    }
    assert_eq(200, $res->status, 'served all the same');
    assert_true(isset($res->json()['payload']['ct']), 'whole');
});

test('a single-use secret is served to exactly one of twenty simultaneous readers', function () use ($http, $token) {
    // Reading the row, serving it, then destroying it leaves a window a whole
    // request wide, and every reader arriving inside it used to receive a copy
    // of a secret promised to one: twenty readers, seventeen copies.
    //
    // The bodies are what is counted, not the statuses. A crash used to come
    // back as 200 with a stack trace inside, which is how this went unnoticed.
    $marker = 'Q0lQSEVSVU5JUVVF';
    $id = $http->createSecret(['burn' => true, 'payload' => [
        'v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 310000, 'pwd' => 0, 'ct' => $marker,
    ]], $token)->json()['id'];

    $responses = $http->parallelGet('/api.php?id=' . $id, 20);
    $served = array_filter($responses, static fn (array $r): bool => str_contains($r['body'], $marker));
    assert_eq(1, count($served), 'exactly one reader receives the secret');

    foreach ($responses as $r) {
        assert_true(!str_contains($r['body'], 'Fatal error'), 'no crash hiding behind a status');
        assert_true(!str_contains($r['body'], 'internal_error'), 'and none reported as a server error');
        assert_true(in_array($r['status'], [200, 404], true), "unexpected status {$r['status']}");
    }
    $log = db()->query('SELECT outcome, COUNT(*) AS n FROM paste_reads WHERE paste_id = ' . db()->quote($id) . ' GROUP BY outcome')->fetchAll(PDO::FETCH_KEY_PAIR);
    assert_eq([1, 19], [(int) ($log['served'] ?? 0), (int) ($log['gone'] ?? 0)], 'the nineteen others are in the log too');
});

test('the access log stops growing once a secret has been read its fill', function () use ($http, $token) {
    // Anyone holding a link can cause a row to be written, carrying 200
    // characters of their choosing — on a spent secret too, since a replayed
    // link is worth recording. Unbounded, that is a stranger filling the disk.
    $id = $http->createSecret([], $token)->json()['id'];
    $max = config()['access_log_max'];
    $seed = db()->prepare('INSERT INTO paste_reads (paste_id, at, outcome, ip, agent) VALUES (?, ?, ?, ?, ?)');
    for ($i = 0; $i < $max - 1; $i++) {
        $seed->execute([$id, time(), 'served', '10.0.0.1', 'seed']);
    }
    $count = static fn (): int => (int) db()->query(
        'SELECT COUNT(*) FROM paste_reads WHERE paste_id = ' . db()->quote($id)
    )->fetchColumn();

    $http->get('/api.php?id=' . $id);
    assert_eq($max, $count(), 'the one that fills the cap is still recorded');
    $http->get('/api.php?id=' . $id);
    $http->get('/api.php?id=' . $id);
    assert_eq($max, $count(), 'and nothing past it');
});
