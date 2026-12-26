<?php
// API tokens: what they open, to whom they belong, and how they end.
declare(strict_types=1);

group('API tokens');

$creates = static fn (string $token): int => (new Http($base))->post('/api.php', json_encode([
    'payload' => ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 600000, 'pwd' => 0, 'ct' => 'C'],
]), ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json'])->status;
$shown = static function (Http $browser): string {
    preg_match('/id="token" readonly value="(stash_[\w-]{43})"/', $browser->get('/tokens.php')->body, $m);
    return $m[1] ?? '';
};

test('a token is shown once, and stored hashed', function () use ($account, $creates, $shown) {
    [$id, $browser] = $account('sec-token');
    assert_eq(302, $browser->submit('/tokens.php', ['action' => 'create', 'name' => 'Backup', 'expires' => ''])->status, 'created');
    $token = $shown($browser);
    assert_eq(201, $creates($token), 'the token displayed works');
    assert_eq('', $shown($browser), 'and is not displayed again');
    assert_not_contains($token, json_encode(db()->query('SELECT * FROM api_tokens')->fetchAll()), 'nor is it in the database');
    delete_account($id);
    assert_eq(401, $creates($token), 'it goes with the account');
});

test('a token opens nothing but the creation of a secret', function () use ($account, $base) {
    [$id] = $account('sec-token-scope', admin: true);
    $headers = ['Authorization' => 'Bearer ' . create_token($id, 'scope', null)];
    foreach (['secrets', 'account', 'tokens', 'admin', 'users', 'invitations', 'index'] as $page) {
        assert_eq(302, (new Http($base))->request('GET', "/$page.php", null, $headers)->status, "$page.php stays closed");
    }
    delete_account($id);
});

test('nobody sees or revokes the tokens of somebody else', function () use ($account, $creates) {
    [$mine, $me] = $account('sec-token-mine');
    [$other, $stranger] = $account('sec-token-other', admin: true);
    $token = create_token($mine, 'private-name', null);
    $row = list_tokens($mine)[0]['id'];
    assert_not_contains('private-name', $stranger->get('/tokens.php')->body, 'not listed, even for an administrator');
    $stranger->submit('/tokens.php', ['action' => 'revoke', 'id' => $row]);
    $me->post('/tokens.php', ['action' => 'revoke', 'id' => $row, 'csrf' => 'wrong']);
    assert_eq(201, $creates($token), 'still there, and not without a CSRF token either');
    $me->submit('/tokens.php', ['action' => 'revoke', 'id' => $row]);
    assert_eq(401, $creates($token), 'its owner can');
    delete_account($mine);
    delete_account($other);
});

test('disabling an account ends its tokens for good', function () use ($account, $creates) {
    [$id] = $account('sec-token-disabled');
    $token = create_token($id, 'x', null);
    change_account($id, 'disable');
    assert_eq(401, $creates($token), 'at once');
    change_account($id, 'enable');
    assert_eq(401, $creates($token), 'and once it is open again');
    delete_account($id);
});

test('a token refused for its name or its date is not created', function () use ($account) {
    [$id, $browser] = $account('sec-token-form');
    foreach ([['name' => ' '], ['name' => 'x', 'expires' => '2020-01-01'], ['name' => 'x', 'expires' => 'soon']] as $fields) {
        $browser->submit('/tokens.php', ['action' => 'create'] + $fields);
        assert_contains('class="error" id="notice"', $browser->get('/tokens.php')->body, json_encode($fields));
    }
    assert_eq([], list_tokens($id), 'none');
    $browser->submit('/tokens.php', ['action' => 'create', 'name' => '<b>x</b>']);
    assert_not_contains('<b>x</b>', $browser->get('/tokens.php')->body, 'its name is only ever text');
    delete_account($id);
});
