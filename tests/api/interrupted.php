<?php
// An answer lost on its way, after the secret was destroyed for it: whoever was
// reading gets it again, for a while, and nobody else does.
declare(strict_types=1);

group('Reading — an answer lost on its way');

$as = static fn (string $reader): array => ['X-Reading' => to_base64url(hash('sha256', $reader, true))];
$read = static fn (string $id, array $headers, string $more = ''): Response => $http->request('GET', "/api.php?id=$id$more", null, $headers);
$done = static fn (string $id, array $headers): Response => $http->request('POST', "/api.php?done=1&id=$id", '', $headers);
$noted = static fn (string $id, string $outcome): int => (int) db()->query(
    "SELECT COUNT(*) FROM paste_reads WHERE outcome = '$outcome' AND paste_id = " . db()->quote($id)
)->fetchColumn();
$late = static fn (string $id): bool => db()->prepare('UPDATE pastes SET reading_until = ? WHERE id = ?')->execute([time() - 1, $id]);

test('the same reader gets a single-use secret again, and nobody else does', function () use ($http, $token, $as, $read, $noted) {
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $first = $read($id, $as('me'));
    assert_eq([200, true], [$first->status, $first->json()['burn']], 'served');
    assert_eq($first->json(), $read($id, $as('me'))->json(), 'the very same answer');
    assert_eq(['pwd' => false, 'resumed' => true, 'burn' => true], $read($id, $as('me'), '&meta=1')->json(), 'the page knows it was reading it');
    assert_eq(1, $noted($id, 'served'), 'which is one reading, not two');

    foreach ([$as('somebody else'), [], ['X-Reading' => ''], ['X-Reading' => find_paste($id)['reading_hash']]] as $other) {
        assert_eq(404, $read($id, $other)->status, 'not with ' . json_encode($other));
        assert_eq(404, $read($id, $other, '&meta=1')->status, 'nor to know whether it is there');
    }
    assert_not_contains($as('me')['X-Reading'], json_encode(find_paste($id)), 'what would open it is not in the database');
});

test('as soon as the reader has it, nothing is left', function () use ($http, $token, $as, $read, $done) {
    $id = $http->createSecret(['burn' => true, 'payload' => sealed_payload(['pwd' => 1])], $token)->json()['id'];
    $read($id, $as('me'));
    $done($id, $as('somebody else'));
    $done($id, []);
    assert_eq(200, $read($id, $as('me'))->status, 'nobody else can say so');
    assert_eq(200, $done($id, $as('me'))->status, 'the reader does');
    $row = find_paste($id);
    assert_eq(['', 0, null, null], [$row['payload'], $row['pwd'], $row['reading_hash'], $row['reading_until']], 'wiped');
    assert_eq(404, $read($id, $as('me'))->status, 'even for them');

    $alive = $http->createSecret(['burn' => true], $token)->json()['id'];
    $done($alive, $as('me'));
    assert_eq(200, $read($alive, $as('me'))->status, 'a secret nobody has read is not concerned');
});

test('after ten minutes it is too late, whether the purge came or not', function () use ($http, $token, $as, $read, $late) {
    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $read($id, $as('me'));
    assert_true(abs(find_paste($id)['reading_until'] - time() - 600) < 5, 'ten minutes');
    $late($id);
    assert_eq(404, $read($id, $as('me'))->status, 'refused');
    assert_eq('', find_paste($id)['payload'], 'and wiped by that visit');

    $id = $http->createSecret(['burn' => true], $token)->json()['id'];
    $read($id, $as('me'));
    run_purge('cron');
    assert_eq(200, $read($id, $as('me'))->status, 'a purge in the meantime leaves it');
    $late($id);
    run_purge('cron');
    assert_eq(['', null], [find_paste($id)['payload'], find_paste($id)['reading_hash']], 'with nobody coming back, the purge wipes it');
});

test('a secret nobody owns leaves no row behind', function () use ($as, $read, $done, $late) {
    $make = static fn (): string => create_paste(json_encode(sealed_payload()), 1, false, null, null)[0];
    [$finished, $purged, $visited, $alive] = [$make(), $make(), $make(), $make()];
    foreach ([$finished, $purged, $visited] as $id) {
        assert_eq([200, 200], [$read($id, $as('me'))->status, $read($id, $as('me'))->status], 'served again');
    }
    $done($finished, $as('me'));
    assert_eq(null, find_paste($finished), 'once read');
    $late($visited);
    $read($visited, $as('me'));
    assert_eq(null, find_paste($visited), 'once somebody comes too late');
    $late($purged);
    purge_readings();
    assert_eq(null, find_paste($purged), 'once purged');
    assert_true(find_paste($alive) !== null, 'and the others stay');
});

test('of twenty readers at once, one is served, however often its browser asks', function () use ($http, $token, $as, $noted) {
    $header = static fn (string $reader): array => ['X-Reading: ' . $as($reader)['X-Reading']];
    foreach ([['burn' => true], ['max_reads' => 1]] as $limits) {
        $id = $http->createSecret($limits, $token)->json()['id'];
        $all = $http->parallelGet("/api.php?id=$id", 20, static fn (int $i): array => $header("reader $i"));
        assert_eq(1, count(array_filter($all, static fn (array $r): bool => $r['status'] === 200)), 'twenty readers');

        $id = $http->createSecret($limits, $token)->json()['id'];
        $all = $http->parallelGet("/api.php?id=$id", 20, static fn (int $i): array => $header('the same'));
        assert_eq([200], array_values(array_unique(array_column($all, 'status'))), 'twenty requests of one reader');
        assert_eq(1, count(array_unique(array_column($all, 'body'))), 'with the same answer');
        assert_eq(1, $noted($id, 'served'), 'and one reading');
    }
});

test('asking again does not spend one more of a number of readings', function () use ($http, $token, $as, $read, $done, $late) {
    $id = $http->createSecret(['max_reads' => 3], $token)->json()['id'];
    $left = static fn (string $reader): array => [$read($id, $as($reader))->json()['left'] ?? null, $read($id, $as($reader))->json()['burn'] ?? null];
    assert_eq([2, false], $left('one'), 'a first reader');
    assert_eq([2, false], $left('one'), 'again');
    assert_true(abs(find_paste($id)['reading_until'] - time() - 600) < 5, 'for ten minutes');
    assert_eq(['pwd' => false, 'resumed' => true, 'burn' => false, 'left' => 2], $read($id, $as('one'), '&meta=1')->json(), 'known to the page');
    $done($id, $as('one'));
    assert_eq([1, false], $left('one'), 'once read, coming back is another reading');
    $late($id);
    assert_eq([0, true], $left('one'), 'and so it is after ten minutes');
    assert_eq([0, true], $left('one'), 'the last one can be asked for again as well');
    assert_eq(404, $read($id, $as('two'))->status, 'by its reader alone');
});

test('deleting or expiring does not wait for the reader', function () use ($http, $token, $as, $read, $user) {
    $owner = (int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn();
    foreach ([['burn' => true], ['max_reads' => 2]] as $limits) {
        $made = $http->createSecret($limits, $token)->json();
        $read($made['id'], $as('me'));
        assert_eq('deleted', delete_by_token($made['id'], $made['delete_token']), 'its link still deletes it');
        assert_eq('', find_paste($made['id'])['payload'], 'at once');
        assert_eq(404, $read($made['id'], $as('me'))->status, 'for the reader too');
        assert_eq('not_found', delete_by_token($made['id'], $made['delete_token']), 'and there is nothing more to delete');
    }
    $id = $http->createSecret(['max_reads' => 3], $token)->json()['id'];
    $read($id, $as('me'));
    assert_true(delete_owned($owner, $id), 'deleted from the list');
    assert_eq(404, $read($id, $as('me'))->status, 'gone for the reader');

    $id = $http->createSecret(['max_reads' => 3, 'expire' => '1h'], $token)->json()['id'];
    $read($id, $as('me'));
    db()->prepare('UPDATE pastes SET expires = ? WHERE id = ?')->execute([time() - 1, $id]);
    assert_eq(404, $read($id, $as('me'))->status, 'expired while being read');
});
