<?php
// POST api.php: who may create a secret, and what is accepted.
declare(strict_types=1);

group('Creation — authentication and CSRF');

test('an anonymous visitor cannot create a secret (401)', function () use ($base) {
    $anon = new Http($base);
    $res = $anon->post('/api.php', json_encode(['payload' => []]), ['Content-Type' => 'application/json']);
    assert_eq(401, $res->status, 'creation refused without a session');
    assert_eq('unauthorized', $res->json()['code'], 'stable code, independent of the language');
});

test('a session without a CSRF token is refused (403)', function () use ($http) {
    $res = $http->post('/api.php', json_encode(['payload' => []]), ['Content-Type' => 'application/json']);
    assert_eq(403, $res->status, 'CSRF required even when authenticated');
});

test('a wrong CSRF token is refused (403)', function () use ($http) {
    $res = $http->createSecret([], str_repeat('0', 64));
    assert_eq(403, $res->status, 'invalid CSRF token rejected');
});

test('a valid creation returns 201, an identifier and a deletion token', function () use ($http, $token) {
    $res = $http->createSecret([], $token);
    assert_eq(201, $res->status, 'creation accepted');
    $d = $res->json();
    assert_matches('/^[A-Za-z0-9_-]{16}$/', $d['id'], '16-character base64url identifier');
    assert_matches('/^[A-Za-z0-9_-]{24}$/', $d['delete_token'], '24-character deletion token');
});

test('two successive creations produce distinct identifiers', function () use ($http, $token) {
    $a = $http->createSecret([], $token)->json()['id'];
    $b = $http->createSecret([], $token)->json()['id'];
    assert_true($a !== $b, 'identifiers not repeated');
});

// ---------------------------------------------------------------------------
group('Creation — payload validation');

foreach (['v', 'iv', 'salt', 'iter', 'pwd', 'ct'] as $field) {
    test("a payload without \"$field\" is refused (400)", function () use ($http, $token, $field) {
        $minimal = sealed_payload();
        unset($minimal[$field]);
        $res = $http->createSecret(['payload' => $minimal], $token);
        assert_eq(400, $res->status, "the \"$field\" field is mandatory");
        assert_eq('incomplete_payload', $res->json()['code'], 'stable code, independent of the language');
    });
}

test('a payload no browser could decrypt is refused (400)', function () use ($http, $token) {
    $good = sealed_payload();
    foreach ([
        ['v' => '1'], ['iv' => 12], ['salt' => null], ['ct' => ['x']], ['ct' => false],
        ['iter' => '310000'], ['iter' => 0], ['iter' => 1.5], ['iter' => 10_000_001],
        ['pwd' => 2], ['pwd' => 'yes'], ['pwd' => null],
    ] as $bad) {
        $res = $http->createSecret(['payload' => $bad + $good], $token);
        assert_eq(400, $res->status, 'rejected: ' . json_encode($bad));
        assert_eq('bad_payload', $res->json()['code'], 'stable code');
    }
    assert_eq(201, $http->createSecret(['payload' => $good], $token)->status, 'the sound one goes through');
});

test('what our own pages and programs write is accepted to the letter, and nothing else', function () use ($http, $token) {
    foreach ([1 => 22, 2 => 28, 3 => 28] as $v => $shortest) {
        $good = sealed_payload(['v' => $v, 'ct' => str_repeat('C', $shortest)]);
        foreach ([
            ['v' => 4], ['v' => 0], ['v' => -2], ['iv' => str_repeat('A', 15)], ['iv' => str_repeat('A', 16) . "\n"], ['iv' => str_repeat('+', 16)],
            ['salt' => str_repeat('B', 21)], ['ct' => str_repeat('C', $shortest - 1)], ['ct' => str_repeat('C', 28) . '='], ['ct' => str_repeat('C', 28) . '<'],
            ['name' => 'report.pdf'],
        ] as $bad) {
            $res = $http->createSecret(['payload' => $bad + $good], $token);
            assert_eq(400, $res->status, "rejected with \"v\": $v: " . json_encode($bad));
            assert_eq('bad_payload', $res->json()['code'], 'stable code');
        }
        assert_eq(201, $http->createSecret(['payload' => $good], $token)->status, 'the sound one goes through');
    }
});

test('a value that cannot be written back is refused, not stored as nothing', function () use ($http, $token) {
    // JSON reads 1e999 as infinity and cannot write it: this used to answer 201
    // and keep an empty payload.
    $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn();
    $before = $count();
    $res = $http->createSecret(['raw' => '{"payload":{"v":1,"iv":"A","salt":"B","iter":1,"pwd":0,"ct":"C","extra":1e999}}'], $token);
    assert_eq(400, $res->status, 'refused');
    assert_eq('bad_payload', $res->json()['code'], 'stable code');
    assert_eq($before, $count(), 'and nothing was created');
});

test('a body that is not JSON is refused (400)', function () use ($http, $token) {
    $res = $http->post('/api.php', 'this is not json', [
        'Content-Type' => 'application/json',
        'X-CSRF-Token' => $token,
    ]);
    assert_eq(400, $res->status, 'invalid JSON rejected');
});

test('a JSON body without a "payload" key is refused (400)', function () use ($http, $token) {
    $res = $http->createSecret(['raw' => ['expire' => '1h']], $token);
    assert_eq(400, $res->status, 'payload is mandatory');
});

test('a "payload" that is not an object is refused (400)', function () use ($http, $token) {
    $res = $http->createSecret(['payload' => 'a string'], $token);
    assert_eq(400, $res->status, 'scalar payload rejected');
});

test('the size limit is exact: max_size passes, one byte more is refused (413)', function () use ($http, $token) {
    $max = max_size();
    $body = json_encode(['payload' => sealed_payload()]);
    // Spaces after the document count towards its size, and change nothing else.
    $sized = static fn (int $bytes): int => $http->createSecret(['raw' => str_pad($body, $bytes)], $token)->status;
    assert_eq(201, $sized($max), 'at the limit');
    assert_eq(413, $sized($max + 1), 'just above');
    assert_eq(413, $sized($max + 5000), 'well above');
    assert_eq(413, $sized(ini_bytes('17M')), 'past what PHP itself accepts, which then hands over nothing');
});

test('the largest secret allowed comes back whole', function () use ($http, $token) {
    // Within the memory PHP gives a request by default, whichever the engine.
    $size = max_size() - 1024;
    $id = $http->createSecret(['payload' => sealed_payload(['ct' => str_repeat('Q', $size)]), 'burn' => true], $token)->json()['id'] ?? '';
    $res = $http->get('/api.php?id=' . $id);
    assert_eq([200, $size], [$res->status, substr_count($res->body, 'Q')], 'to the byte');
});

test('the limit is set by a variable, and never above what PHP accepts', function () use ($user, $pass) {
    $post = ini_bytes((string) ini_get('post_max_size'));
    // As in production: PHP would print its own warning before our answer.
    $ini = sys_get_temp_dir() . '/stashbin-quiet';
    @mkdir($ini);
    file_put_contents("$ini/quiet.ini", 'display_errors = Off');
    foreach (['1M' => 1024 ** 2, '999M' => $post] as $set => $max) {
        with_instance(['STASHBIN_MAX_SIZE' => $set, 'PHP_INI_SCAN_DIR' => ":$ini"], static function (string $address) use ($user, $pass, $max, $post): void {
            $http = new Http($address);
            $token = $http->login($user, $pass);
            assert_contains("data-max=\"$max\"", $http->get('/index.php')->body, 'what the form goes by');
            $res = $http->createSecret(['raw' => str_repeat(' ', $max + 1)], $token);
            assert_eq(413, $res->status, 'one byte more is refused');
            // Past its own limit, PHP answers by itself since 8.6.
            if ($max < $post) {
                assert_eq('too_large', $res->json()['code'], 'and said to be too large');
            }
        });
    }
});

test('large content that stays under the limit is accepted', function () use ($http, $token) {
    $res = $http->createSecret([
        'payload' => sealed_payload(['ct' => str_repeat('Q', 512 * 1024)]),
    ], $token);
    assert_eq(201, $res->status, '512 KiB accepted');
});

// ---------------------------------------------------------------------------
group('Creation — lifetimes');

test('an unknown lifetime is refused (400)', function () use ($http, $token) {
    $res = $http->createSecret(['expire' => '42centuries'], $token);
    assert_eq(400, $res->status, 'nonexistent lifetime key rejected');
    assert_eq('unknown_expiration', $res->json()['code'], 'stable code, independent of the language');
});

test('a lifetime that is not a string is refused (400), not a crash', function () use ($http, $token) {
    foreach ([[], ['1h'], 1.5, 42, true] as $bad) {
        $res = $http->createSecret(['expire' => $bad], $token);
        assert_eq(400, $res->status, 'rejected: ' . json_encode($bad));
        assert_eq('unknown_expiration', $res->json()['code'], 'stable code');
    }
});

foreach (['1h' => 3600, '1d' => 86400, '1w' => 604800, '1m' => 2592000] as $key => $seconds) {
    test("\"$key\" sets an expiry at +$seconds seconds", function () use ($http, $token, $key, $seconds) {
        $before = time();
        $id = $http->createSecret(['expire' => $key], $token)->json()['id'];
        $stored = db()->query('SELECT expires FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
        assert_true(is_int($stored), 'expiry stored as an integer');
        // One second of tolerance: the request may straddle a clock tick.
        assert_true(
            abs($stored - ($before + $seconds)) <= 1,
            "expiry expected around " . ($before + $seconds) . ", got $stored"
        );
    });
}

test('a secret without an end is not on offer, unless an administrator says so', function () use ($http, $token, $user, $pass) {
    $res = $http->createSecret(['expire' => 'never'], $token);
    assert_eq([400, 'unknown_expiration'], [$res->status, $res->json()['code']], 'refused');
    with_config("'1m'    => 2592000,", "'1m' => 2592000, 'never' => null,", static function (string $at) use ($user, $pass): void {
        $person = new Http($at);
        $token = $person->login($user, $pass);
        assert_contains('data-forever', $person->get('/index.php')->body, 'in the form, which warns about it');
        $made = $person->createSecret(['expire' => 'never'], $token)->json();
        $stored = db()->query('SELECT expires FROM pastes WHERE id = ' . db()->quote($made['id']))->fetchColumn();
        assert_eq([null, null], [$made['expires'], $stored], 'no expiry at all');
    });
});

test('with nothing specified, the configured default lifetime applies', function () use ($http, $token) {
    $before = time();
    $id = $http->createSecret([], $token)->json()['id'];
    $stored = db()->query('SELECT expires FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    $expected = config()['expirations'][config()['default_expiration']];
    assert_true(abs($stored - ($before + $expected)) <= 1, 'default lifetime applied');
});

test('a chosen instant is stored as sent', function () use ($http, $token) {
    $at = time() + 12345;
    $id = $http->createSecret(['raw' => [
        'payload' => sealed_payload(),
        'expire' => 'custom',
        'expires_at' => $at,
    ]], $token)->json()['id'];
    $stored = db()->query('SELECT expires FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq($at, $stored, 'the instant asked for, to the second');
});

test('a chosen instant in the past is refused (400)', function () use ($http, $token) {
    $res = $http->createSecret(['raw' => [
        'payload' => sealed_payload(),
        'expire' => 'custom',
        'expires_at' => time() - 60,
    ]], $token);
    assert_eq(400, $res->status, 'a date already past creates nothing');
    assert_eq('bad_expiry', $res->json()['code'], 'stable code');
});

test('"custom" without an instant is refused (400)', function () use ($http, $token) {
    // Silently falling back to the default lifetime would give the secret a
    // life its author never asked for.
    $res = $http->createSecret(['expire' => 'custom'], $token);
    assert_eq(400, $res->status, 'no instant, no secret');
    assert_eq('bad_expiry', $res->json()['code'], 'stable code');
});

test('a chosen instant beyond year 9999 is refused (400)', function () use ($http, $token) {
    $res = $http->createSecret(['raw' => [
        'payload' => sealed_payload(),
        'expire' => 'custom',
        'expires_at' => 253402300800,
    ]], $token);
    assert_eq(400, $res->status, 'a mistyped year is refused');
});

test('a secret with a chosen expiry dies at that instant, like any other', function () use ($http, $token) {
    $id = $http->createSecret(['raw' => [
        'payload' => sealed_payload(),
        'expire' => 'custom',
        'expires_at' => time() + 3600,
    ]], $token)->json()['id'];
    assert_eq(200, $http->get('/api.php?id=' . $id)->status, 'readable before its instant');

    db()->prepare('UPDATE pastes SET expires = ? WHERE id = ?')->execute([time() - 1, $id]);
    assert_eq(404, $http->get('/api.php?id=' . $id)->status, 'gone once past');
    $cause = db()->query('SELECT gone_cause FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq('expired', $cause, 'and reported as expired, not as something else');
});

test('single use is true or false, never a guess (400)', function () use ($http, $token) {
    foreach (['false', 'true', 1, 0, []] as $value) {
        assert_eq(400, $http->createSecret(['burn' => $value], $token)->status, var_export($value, true));
    }
});

$minimal = sealed_payload();

test('a field that means nothing is refused by name, not ignored (400)', function () use ($http, $token, $minimal) {
    // Each of these used to create a secret less protected than was asked.
    $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM pastes')->fetchColumn();
    $before = $count();
    foreach (['max_read' => 1, 'expires' => '1h', 'Burn' => true, 'title' => 'x'] as $field => $value) {
        $res = $http->createSecret(['raw' => ['payload' => $minimal, $field => $value]], $token);
        assert_eq([400, 'unknown_field'], [$res->status, $res->json()['code']], $field);
        assert_contains("$field.", $res->json()['error'], 'named');
        assert_contains('max_reads', $res->json()['error'], 'beside what is accepted');
    }
    $res = $http->createSecret(['raw' => ['payload' => $minimal, str_repeat('é', 5000) => 1]], $token);
    assert_true($res->status === 400 && strlen($res->body) < 1000, 'without sending a long one back');
    assert_eq($before, $count(), 'nothing created');
});

test('an instant sent without asking for "custom" is refused, not ignored (400)', function () use ($http, $token, $minimal) {
    foreach ([[], ['expire' => '1d']] as $lifetime) {
        $res = $http->createSecret(['raw' => ['payload' => $minimal, 'expires_at' => time() + 600] + $lifetime], $token);
        assert_eq([400, 'bad_expiry'], [$res->status, $res->json()['code']], json_encode($lifetime));
    }
});

test('an error says which field is wrong, or what is on offer', function () use ($http, $token, $minimal) {
    $said = static fn (array $body): string => $http->createSecret(['raw' => $body], $token)->json()['error'];
    assert_contains('burn', $said(['payload' => $minimal, 'burn' => 'true']), 'the field');
    assert_contains('1h, 1d, 1w, 1m, custom', $said(['payload' => $minimal, 'expire' => '2h']), 'the lifetimes');
    assert_contains('payload', $said([]), 'what is missing');
});

test('the answer says what was understood', function () use ($http, $token, $minimal) {
    $answer = static fn (array $body): array => $http->createSecret(['raw' => ['payload' => $minimal] + $body], $token)->json();
    $at = time() + 600;
    $chosen = $answer(['expire' => 'custom', 'expires_at' => $at, 'max_reads' => 3]);
    assert_eq([$at, 3], [$chosen['expires'], $chosen['max_reads']], 'the instant and the number of reads');
    assert_eq(null, $answer(['expire' => '1d'])['max_reads'], 'no limit');
    assert_eq(1, $answer(['burn' => true])['max_reads'], 'single use');
});

test('a date already past for the server is explained to a person, not to a programmer', function () use ($http, $token) {
    $res = $http->createSecret(['expire' => 'custom', 'expires_at' => time() - 60], $token);
    assert_eq([400, 'bad_expiry'], [$res->status, $res->json()['code']], 'refused');
    assert_contains('Vérifiez l’heure de votre appareil', $res->json()['error'], 'what to look at');
    assert_not_contains('expires_at', $res->json()['error'], 'without the name of a field');
});
