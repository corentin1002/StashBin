<?php
// Creating a secret with a token rather than a password.
declare(strict_types=1);

group('Creation by a program — API tokens');

$self = (int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn();
$bearing = static fn (string $token, ?array $body = null, array $headers = [], ?string $address = null): Response
    => (new Http($address ?? $base))->post('/api.php', json_encode($body ?? [
        'payload' => ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 600000, 'pwd' => 0, 'ct' => 'C'], 'expire' => '1h',
    ]), $headers + ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json']);

test('a token is enough to create a secret, which its owner finds in their list', function () use ($bearing, $http, $self) {
    $token = create_token($self, 'script', null);
    assert_eq(null, list_tokens($self)[0]['last_used'], 'never used');
    $res = $bearing($token);
    assert_eq(201, $res->status, $res->body);
    assert_eq([], preg_grep('/^stashbin=/', $res->headerAll('Set-Cookie')), 'no session opened');
    assert_contains($res->json()['id'], $http->get('/secrets.php')->body, 'listed for this account');
    assert_true(abs(list_tokens($self)[0]['last_used'] - time()) < 30, 'and its owner sees that it is used');
    assert_eq(201, $bearing($token, null, ['Authorization' => "bearer  $token"])->status, 'however the scheme is written');
});

test('an expired, revoked or invented token creates nothing (401)', function () use ($bearing, $self) {
    $revoked = create_token($self, 'revoked', null);
    revoke_token($self, list_tokens($self)[0]['id']);
    $live = create_token($self, 'live', time() + 60);
    foreach (['expired' => create_token($self, 'expired', time() - 1), 'revoked' => $revoked, 'invented' => 'stash_nothing', 'its digest' => hash('sha256', $live)] as $why => $token) {
        $res = $bearing($token);
        assert_eq([401, 'bad_token'], [$res->status, $res->json()['code']], $why);
        assert_contains('Bearer', (string) $res->header('WWW-Authenticate'), 'the scheme is named');
    }
    assert_eq(201, $bearing($live)->status, 'one that expires later works');
    assert_eq(0, (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(), 'and nobody is locked out of signing in');
});

test('what another site could have a browser send is refused with a token too (415)', function () use ($bearing, $self) {
    $res = $bearing(create_token($self, 'typed', null), null, ['Content-Type' => 'text/plain']);
    assert_eq([415, 'json_expected'], [$res->status, $res->json()['code']], 'JSON only');
});

test('a token can leave the encryption to a server that allows it', function () use ($bearing, $self) {
    $token = create_token($self, 'clear', null);
    assert_eq('encryption_disabled', $bearing($token, ['secret' => 'x'])->json()['code'], 'not by default');
    with_instance(['STASHBIN_SERVER_ENCRYPTION' => '1'], static function (string $address) use ($bearing, $token): void {
        assert_contains('/view.php?id=', $bearing($token, ['secret' => 'x'], [], $address)->json()['link'] ?? '', 'the link');
    });
});

test('the client uses a token when it has one', function () use ($base, $self) {
    $env = ['STASHBIN_URL' => $base, 'STASHBIN_USER' => '', 'STASHBIN_PASS' => ''];
    [$code, $printed] = run_cli('../clients/stash.php', [], 'x', ['STASHBIN_TOKEN' => create_token($self, 'client', null)] + $env);
    assert_eq(0, $code, $printed);
    assert_contains('/view.php?id=', $printed, 'the link');
    [$code, $printed] = run_cli('../clients/stash.php', [], 'x', ['STASHBIN_TOKEN' => 'stash_wrong'] + $env);
    assert_eq(1, $code, 'refused');
    assert_contains('Refused (HTTP 401)', $printed, 'and says so');
    db()->exec('DELETE FROM api_tokens');
});
