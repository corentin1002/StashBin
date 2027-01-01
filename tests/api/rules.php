<?php
// The rules an administrator imposes on every new secret, by every way in.
declare(strict_types=1);

group('Rules imposed on new secrets');

$ruling = static fn (array $rules, callable $use) => with_instance($rules + ['STASHBIN_SERVER_ENCRYPTION' => '1'], $use);
$script = create_token((int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn(), 'rules', null);
$sending = static fn (string $at, array $body): Response => (new Http($at))->post('/api.php', json_encode($body), [
    'Authorization' => "Bearer $script", 'Content-Type' => 'application/json',
]);
$sealed = static fn (int $pwd = 0): array => ['payload' => ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 310000, 'pwd' => $pwd, 'ct' => 'C']];

test('past the longest lifetime, nothing is created, whichever way it is asked (403)', function () use ($ruling, $sending, $sealed) {
    $ruling(['STASHBIN_MAX_LIFETIME' => '86400'], static function (string $at) use ($sending, $sealed): void {
        $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn();
        $before = $count();
        $custom = static fn (int $in): array => ['expire' => 'custom', 'expires_at' => time() + $in];
        foreach (['a week' => ['expire' => '1w'], 'never' => ['expire' => 'never'], 'a date' => $custom(90000)] as $what => $ask) {
            foreach (['encrypted' => $sealed(), 'in the clear' => ['secret' => 'x']] as $how => $content) {
                $res = $sending($at, $content + $ask);
                assert_eq([403, 'against_rules'], [$res->status, $res->json()['code']], "$what, $how");
                assert_contains('1h, 1d', $res->json()['error'], 'what is allowed is named');
                assert_not_contains('1w', $res->json()['error'], 'and nothing else');
            }
        }
        $unknown = $sending($at, $sealed() + ['expire' => '42centuries']);
        assert_eq(400, $unknown->status, 'a lifetime that does not exist');
        assert_contains('1h, 1d, custom', $unknown->json()['error'], 'is answered with what is allowed here, and nothing else');
        assert_eq($before, $count(), 'nothing created');
        foreach ([['expire' => '1d'], $custom(86000)] as $ask) {
            assert_eq(201, $sending($at, $sealed() + $ask)->status, 'within the rule');
        }
        $default = $sending($at, $sealed())->json()['expires'];
        assert_true(abs($default - time() - 86400) < 10, 'nothing said: the longest allowed, and the answer tells');
    });
});

test('past the highest number of reads, or without one, nothing is created (403)', function () use ($ruling, $sending, $sealed) {
    $ruling(['STASHBIN_MAX_READS' => '3'], static function (string $at) use ($sending, $sealed): void {
        foreach ([[], ['max_reads' => null], ['max_reads' => 4], ['burn' => false]] as $ask) {
            $res = $sending($at, $sealed() + $ask);
            assert_eq([403, 'against_rules'], [$res->status, $res->json()['code']], json_encode($ask));
            assert_contains('3', $res->json()['error'], 'the limit is named');
        }
        assert_eq([3, 1], [$sending($at, $sealed() + ['max_reads' => 3])->json()['max_reads'], $sending($at, $sealed() + ['burn' => true])->json()['max_reads']], 'within the rule');
    });
});

test('the page is held to the same rules as a program', function () use ($ruling, $user, $pass) {
    $ruling(['STASHBIN_MAX_READS' => '3'], static function (string $at) use ($user, $pass): void {
        $person = new Http($at);
        $token = $person->login($user, $pass);
        assert_eq('against_rules', $person->createSecret([], $token)->json()['code'], 'a page kept from before the rule');
    });
});

test('a new rule leaves the secrets already there as they are', function () use ($ruling, $sending, $sealed, $base) {
    $id = $sending($base, $sealed() + ['expire' => 'never'])->json()['id'];
    $ruling(['STASHBIN_MAX_LIFETIME' => '3600', 'STASHBIN_MAX_READS' => '1'], static function (string $at) use ($id): void {
        foreach ([1, 2] as $time) {
            assert_eq(200, (new Http($at))->get("/api.php?id=$id")->status, "read $time");
        }
    });
});

test('a rule nobody can understand stops creation, and the health page says why', function () use ($ruling, $sending, $sealed, $user, $pass) {
    $ruling(['STASHBIN_MAX_LIFETIME' => 'a week'], static function (string $at) use ($sending, $sealed, $user, $pass): void {
        assert_eq(500, $sending($at, $sealed(1) + ['expire' => '1h', 'burn' => true])->status, 'nothing created');
        $person = new Http($at);
        // Straight there: the creation page, where signing in leads, is what stopped.
        assert_eq(302, $person->attemptLogin($user, $pass)->status, 'signing in still works');
        $page = $person->get('/admin.php');
        assert_matches('/data-check="rules" data-level="error"/', $page->body, 'reported');
        assert_contains('a week', $page->body, 'with the value');
    });
});

test('the client passes on what the site refuses', function () use ($ruling, $script) {
    $ruling(['STASHBIN_MAX_READS' => '3'], static function (string $at) use ($script): void {
        $env = ['STASHBIN_URL' => $at, 'STASHBIN_TOKEN' => $script];
        [$code, $printed] = run_cli('../clients/stash.php', [], 'x', $env);
        assert_eq(1, $code, 'refused');
        assert_contains('Refused (HTTP 403)', $printed, 'and says so');
        [$code, $printed] = run_cli('../clients/stash.php', ['--reads=3'], 'x', $env);
        assert_eq(0, $code, $printed);
    });
    db()->exec('DELETE FROM api_tokens');
});
