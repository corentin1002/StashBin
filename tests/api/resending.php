<?php
// Sending the same creation again: what a page or a program does when the answer
// was lost on its way, without knowing whether the secret exists.
declare(strict_types=1);

group('Creation — sending again');

$key = static fn (): string => random_token(16);
$sealed = static fn (string $ct): array => ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 600000, 'pwd' => 0, 'ct' => $ct];

test('the same request sent twice creates one secret, and gets the same answer', function () use ($http, $token, $key, $sealed) {
    foreach ([['burn' => true, 'expire' => '1h'], ['max_reads' => 3], []] as $limits) {
        $request = ['idempotency_key' => $key(), 'payload' => $sealed('once')] + $limits;
        $first = $http->createSecret($request, $token);
        assert_eq(201, $first->status, 'created');
        // Later: the end must be that of the secret, not of a new one.
        db()->prepare('UPDATE pastes SET expires = expires - 60 WHERE id = ?')->execute([$first->json()['id']]);
        $again = $http->createSecret($request, $token);
        assert_eq(201, $again->status, 'not an error');
        $expected = $first->json();
        $expected['expires'] = $expected['expires'] === null ? null : $expected['expires'] - 60;
        assert_eq($expected, $again->json(), 'the same secret');
        assert_eq('deleted', delete_by_token($again->json()['id'], $again->json()['delete_token']), 'and the token deletes it');
    }
});

test('twenty of the same request at once create one secret', function () use ($user, $sealed, $key) {
    $owner = (int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn();
    foreach (range(1, 5) as $round) {
        $printed = at_once(
            '[, , , $key, $me, $stored] = $argv; echo create_once($key, $stored, 1, false, null, (int) $me)["id"] ?? "none";',
            array_fill(0, 20, [$key(), $owner, json_encode($sealed("round $round"))])
        );
        assert_eq(1, count(array_unique($printed)), 'one identifier: ' . implode(' ', $printed));
        assert_matches('/^[\w-]{16}$/', $printed[0], 'a real one');
    }
});

test('a key never gives a secret that is not what was asked for (409)', function () use ($http, $token, $key, $sealed) {
    $request = ['idempotency_key' => $key(), 'payload' => $sealed('mine'), 'max_reads' => 2];
    $id = $http->createSecret($request, $token)->json()['id'];
    foreach (['another content' => ['payload' => $sealed('other')], 'fewer reads' => ['max_reads' => 1], 'no limit' => ['max_reads' => null], 'another link' => ['link_proof' => link_proof('another')]] as $what => $change) {
        $res = $http->createSecret($change + $request, $token);
        assert_eq([409, 'key_reused'], [$res->status, $res->json()['code']], $what);
    }
    assert_contains('"mine"', find_paste($id)['payload'], 'and the first one is untouched');

    foreach (['expired' => 'UPDATE pastes SET expires = 1 WHERE id = ?', 'deleted' => null] as $what => $sql) {
        $request = ['idempotency_key' => $key(), 'payload' => $sealed($what)];
        $first = $http->createSecret($request, $token)->json();
        $sql === null ? delete_by_token($first['id'], $first['delete_token']) : db()->prepare($sql)->execute([$first['id']]);
        assert_eq(409, $http->createSecret($request, $token)->status, "$what: a dead link is not handed out");
    }
    // Over HTTP, the purge may have been there first.
    $sent = $key();
    create_once($sent, '{}', null, false, time() - 1, null);
    assert_eq(null, create_once($sent, '{}', null, false, time() + 60, null), 'expired, and not purged yet');
});

test('a key is worth nothing in another account, and is not kept', function () use ($base, $http, $token, $key, $sealed, $user) {
    $request = ['idempotency_key' => $key(), 'payload' => $sealed('shared key')];
    $mine = $http->createSecret($request, $token)->json();
    assert_not_contains($request['idempotency_key'], json_encode(find_paste($mine['id'])), 'nothing of it in the database');
    assert_not_contains($mine['delete_token'], json_encode(find_paste($mine['id'])), 'nor of the deletion token');
    $colleague = 'resend-' . bin2hex(random_bytes(4));
    $account = create_account($colleague, password_hash('their password', PASSWORD_DEFAULT));
    $them = new Http($base);
    $theirs = $them->createSecret($request, $them->login($colleague, 'their password'));
    assert_eq(201, $theirs->status, 'the same key, the same payload, somebody else: a secret of their own');
    assert_true(array_intersect([$mine['id'], $mine['delete_token']], $theirs->json()) === [], 'which says nothing of mine');
    delete_account($account);
    $names = names_from_key($request['idempotency_key'], null);
    foreach ([1000001, null] as $other) {
        assert_true(!in_array($mine['id'], names_from_key($request['idempotency_key'], $other), true), 'another owner, another identifier');
    }
    assert_eq([16, 24], array_map('strlen', $names), 'the usual lengths');
});

test('a key too short to be left to chance, or sent with a clear text, is refused (400)', function () use ($http, $token, $key, $sealed) {
    foreach (['', 'short', str_repeat('a', 21), str_repeat('a', 65), str_repeat('é', 22), str_repeat('a', 22) . "\n", 12, true, ['x']] as $bad) {
        $res = $http->createSecret(['idempotency_key' => $bad, 'payload' => $sealed('x')], $token);
        assert_eq([400, 'bad_request'], [$res->status, $res->json()['code']], json_encode($bad));
        assert_contains('idempotency_key', $res->json()['error'], 'and named');
    }
});
