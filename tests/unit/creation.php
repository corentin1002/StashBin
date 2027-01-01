<?php
// What a request that creates a secret may ask for.
declare(strict_types=1);

group('A request to create — asked_secret()');

$sealed = static fn (array $more = []): array => $more + ['payload' => [
    'v' => 3, 'iv' => str_repeat('A', 16), 'salt' => str_repeat('A', 22), 'iter' => 600000, 'pwd' => 1, 'ct' => str_repeat('A', 40),
]];
// The name of what is answered, or what was understood.
$asked = static function (array $body, bool $program = true, int $size = 500): string|array {
    try {
        return asked_secret($body, $size, $program);
    } catch (Refusal $no) {
        return $no->name . ($no->say === null ? '' : " ($no->say)");
    }
};

test('what it asks for is understood as the storage takes it', function () use ($sealed, $asked) {
    $key = str_repeat('k', 22);
    $proof = str_repeat('p', 43);
    [$secret, $urlKey] = $asked($sealed(['expire' => '1h', 'max_reads' => 3, 'idempotency_key' => $key, 'link_proof' => $proof]));
    assert_eq(null, $urlKey, 'no key of ours to give back');
    assert_true(abs($secret['expires'] - time() - 3600) < 2, 'an hour');
    assert_eq(json_encode($sealed()['payload']), $secret['payload'], 'the payload as it came');
    assert_eq([$key, $proof, 3, true], [$secret['key'], $secret['proof'], $secret['reads'], $secret['password']], 'and the rest');
});

test('each mistake has its name, the first one met', function () use ($sealed, $asked) {
    $payload = $sealed()['payload'];
    foreach ([
        'unknown_field' => $sealed(['max_read' => 1, 'burn' => 'yes']),
        'bad_request (bad_field)' => $sealed(['burn' => 'yes']),
        'bad_request (password_alone)' => $sealed(['password' => 'x']),
        'bad_request (nothing_to_store)' => [],
        'incomplete_payload' => ['payload' => array_diff_key($payload, ['ct' => 1])],
        'bad_payload' => ['payload' => ['ct' => 'short'] + $payload],
        'bad_reads' => $sealed(['max_reads' => 0]),
        'bad_expiry' => $sealed(['expires_at' => time() + 60]),
        'unknown_expiration' => $sealed(['expire' => '2y']),
        'encryption_disabled' => ['secret' => 'in clear'],
    ] as $name => $body) {
        assert_eq($name, $asked($body), $name);
    }
    assert_eq('bad_expiry (past_expiry)', $asked($sealed(['expire' => 'custom', 'expires_at' => 5]), program: false), 'said to a person in other words');
});

test('a page never has its text encrypted by the server', function () use ($asked) {
    assert_eq('bad_request (nothing_to_store)', $asked(['secret' => 'in clear'], program: false), 'not even asked');
});

test('what a request asks for is a number, no limit, or a mistake', function () {
    foreach ([[false, null, null], [true, null, 1], [true, 1, 1], [false, 1, 1], [false, 3, 3], [false, 100, 100]] as [$burn, $reads, $limit]) {
        assert_eq($limit, read_limit($burn, $reads), json_encode([$burn, $reads]));
    }
    foreach ([[false, 0], [false, -1], [false, 101], [false, '3'], [false, 2.0], [false, true], [false, []], [true, 2]] as [$burn, $reads]) {
        assert_eq(false, read_limit($burn, $reads), 'refused: ' . json_encode([$burn, $reads]));
    }
});

group('Chosen expiry — custom_expiry()');

$now = 1_700_000_000;

test('accepts an instant in the future', function () use ($now) {
    assert_eq($now + 3600, custom_expiry($now + 3600, $now), 'timestamp returned as given');
});

test('accepts a numeric string, since JSON is not always typed', function () use ($now) {
    assert_eq($now + 60, custom_expiry((string) ($now + 60), $now), 'digits accepted');
});

test('refuses an instant already past, and the present second', function () use ($now) {
    // Not corrected, refused: a secret outliving what its author asked for is
    // the one mistake here that cannot be undone.
    assert_eq(null, custom_expiry($now - 1, $now), 'a second ago');
    assert_eq(null, custom_expiry($now, $now), 'the very second');
});

test('refuses a mistyped year rather than storing it', function () use ($now) {
    // The bound is the end of year 9999, which is what a date input can hold:
    // a guard against a slip of the keyboard, not a policy — "never" is offered
    // in the list above the field.
    assert_eq(null, custom_expiry(253402300800, $now), 'past year 9999');
    assert_true(custom_expiry(253402300799, $now) !== null, 'the bound itself is fine');
});

test('refuses anything that is not a whole number of seconds', function () use ($now) {
    foreach ([null, true, 1.5, '12abc', '', [], '2026-08-05T18:30', $now . '.5'] as $bad) {
        assert_eq(null, custom_expiry($bad, $now), 'rejected: ' . var_export($bad, true));
    }
});
