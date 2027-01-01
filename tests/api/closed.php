<?php
// The API as it is delivered: closed to programs, without the site noticing.
declare(strict_types=1);

group('The API, closed until the administrator opens it');

$closed = static fn (callable $use, array $more = []) => with_instance(['STASHBIN_API' => '0', 'STASHBIN_SERVER_ENCRYPTION' => '1'] + $more, $use);
$self = (int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn();
$issued = create_token($self, 'from before', null);
$sends = static fn (string $at, string $credentials, array $content): Response => (new Http($at))->post('/api.php', json_encode($content), [
    'Authorization' => $credentials, 'Content-Type' => 'application/json',
]);
$contents = [
    'encrypted' => ['payload' => ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 600000, 'pwd' => 0, 'ct' => 'C']],
    'in the clear' => ['secret' => 'x'],
];

test('no program creates anything, whoever it is and whatever it sends (403)', function () use ($closed, $sends, $contents, $issued, $user, $pass) {
    $who = ['a token' => "Bearer $issued", 'an account' => 'Basic ' . base64_encode("$user:$pass")];
    $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn();
    $before = $count();
    foreach (['with accounts' => [], 'open to all' => ['STASHBIN_AUTH' => '0']] as $instance => $setting) {
        $closed(static function (string $at) use ($sends, $contents, $who, $instance): void {
            foreach ($who as $name => $credentials) {
                foreach ($contents as $how => $content) {
                    $res = $sends($at, $credentials, $content);
                    assert_eq([403, 'api_closed'], [$res->status, $res->json()['code']], "$name, $how, $instance");
                }
            }
        }, $setting);
    }
    assert_eq($before, $count(), 'nothing created');
});

test('it is no place to try passwords, nor does it ask for one', function () use ($closed, $sends, $contents, $user) {
    $closed(static function (string $at) use ($sends, $contents, $user): void {
        $tried = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
        $before = $tried();
        assert_eq('api_closed', $sends($at, 'Basic ' . base64_encode("$user:wrong"), $contents['encrypted'])->json()['code'], 'the same answer as for the right one');
        assert_eq($before, $tried(), 'nothing tried');
        $nobody = (new Http($at))->post('/api.php', '{}', ['Content-Type' => 'application/json']);
        assert_eq([401, []], [$nobody->status, $nobody->headerAll('WWW-Authenticate')], 'no invitation to send a password');
    });
});

test('the site goes on as before, and no longer speaks of programs', function () use ($closed, $user, $pass) {
    run_cli('user.php', ['add', 'without-token'], "$pass\n");
    $closed(static function (string $at) use ($user, $pass): void {
        $person = new Http($at);
        $res = $person->createSecret([], $person->login($user, $pass));
        assert_eq(201, $res->status, 'a secret is created from the page');
        assert_eq(200, (new Http($at))->get('/api.php?id=' . $res->json()['id'])->status, 'and read');
        assert_contains('href="tokens.php', $person->get('/index.php')->body, 'the way to the tokens, for whoever has some to revoke');
        $other = new Http($at);
        $other->login('without-token', $pass);
        assert_not_contains('href="tokens.php', $other->get('/index.php')->body, 'and for nobody else');
        assert_not_contains('envoyer un secret en clair', $person->get('/about.php')->body, 'nor anything sent in the clear');
    });
});

test('tokens can be revoked while it is closed, not created, and those left work once it opens', function () use ($closed, $sends, $contents, $issued, $self, $user, $pass, $base) {
    $extra = create_token($self, 'to revoke', null);
    $closed(static function (string $at) use ($self, $user, $pass): void {
        $person = new Http($at);
        $person->login($user, $pass);
        $page = $person->get('/tokens.php')->body;
        assert_contains('L’administrateur n’a pas ouvert l’API', $page, 'says so');
        assert_not_contains('id="create-token"', $page, 'no form');
        $person->submit('/tokens.php', ['action' => 'create', 'name' => 'forced', 'expires' => '']);
        assert_true(!in_array('forced', array_column(list_tokens($self), 'name'), true), 'nor by asking without it');
        $row = array_column(list_tokens($self), 'id', 'name')['to revoke'];
        $person->submit('/tokens.php', ['action' => 'revoke', 'id' => $row]);
    });
    assert_eq(401, $sends($base, "Bearer $extra", $contents['encrypted'])->status, 'revoked for good');
    assert_eq(201, $sends($base, "Bearer $issued", $contents['encrypted'])->status, 'the other one is back');
});

test('the client says who can open it', function () use ($closed, $issued) {
    $closed(static function (string $at) use ($issued): void {
        [$code, $printed] = run_cli('../clients/stash.php', [], 'x', ['STASHBIN_URL' => $at, 'STASHBIN_TOKEN' => $issued]);
        assert_eq(1, $code, 'refused');
        assert_contains('only its administrator can open it', $printed, 'and by whom');
    });
    db()->exec('DELETE FROM api_tokens');
    run_cli('user.php', ['del', 'without-token']);
});
