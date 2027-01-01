<?php
// src/pastes.php and src/maintenance.php
declare(strict_types=1);

group('Purging expired secrets — purge_expired()');

$seed = static function (string $id, ?int $expires): void {
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute([$id, '{}', 0, 'hash', time(), $expires]);
};
$exists = static fn (string $id): bool
    => (bool) db()->query("SELECT 1 FROM pastes WHERE id='" . $id . "'")->fetchColumn();

test('deletes a secret whose date has passed', function () use ($seed, $exists) {
    $seed('purge-passe', time() - 60);
    purge_expired();
    assert_true(!$exists('purge-passe'), 'expired secret removed');
});

test('keeps a secret that is still valid', function () use ($seed, $exists) {
    $seed('purge-futur', time() + 3600);
    purge_expired();
    assert_true($exists('purge-futur'), 'unexpired secret kept');
});

test('keeps a secret with no expiry', function () use ($seed, $exists) {
    $seed('purge-jamais', null);
    purge_expired();
    assert_true($exists('purge-jamais'), '"never" survives the purge');
});

test('keeps a secret expiring on the very second', function () use ($seed, $exists) {
    // The condition is "expires < time()": the exact instant must not purge.
    $seed('purge-limite', time());
    purge_expired();
    assert_true($exists('purge-limite'), 'the bound is exclusive');
});

test('looks expired secrets up instead of reading the whole table', function () {
    // The table holds the ciphertexts: going through it on every creation gets
    // slower with every secret stored, however few have expired.
    foreach ([
        "UPDATE pastes SET payload = '' WHERE expires IS NOT NULL AND expires < 1 AND gone IS NULL AND owner_id IS NOT NULL",
        'DELETE FROM pastes WHERE expires IS NOT NULL AND expires < 1 AND owner_id IS NULL',
    ] as $sql) {
        $plan = implode(' / ', array_column(db()->query("EXPLAIN QUERY PLAN $sql")->fetchAll(), 'detail'));
        assert_matches('/SEARCH pastes USING (COVERING )?INDEX .*expires</', $plan, 'found by date');
        assert_not_contains('SCAN pastes', $plan, 'no full read');
    }
});

test('nothing is erased on the word of a clock that has just jumped', function () use ($seed, $exists) {
    db()->exec("DELETE FROM milestones WHERE name IN ('clock', 'clock_doubt')");
    $now = time();
    assert_true(clock_trusted($now), 'the first time it is asked');
    assert_true(clock_trusted($now + 2 * 86400), 'a weekend without anybody');
    $ahead = $now + 30 * 86400;
    assert_eq([false, false], [clock_trusted($ahead), clock_trusted($ahead + 3600)], 'a month at once');
    assert_true(clock_trusted($now + 2 * 86400 + 60), 'the clock is set right: nothing was lost');
    assert_eq(null, last_milestone('clock_doubt'), 'and nothing is left of it');
    assert_true(!clock_trusted($ahead), 'again');
    assert_true(clock_trusted($ahead + 86400), 'a day later, it was the site that nobody visited');

    $seed('purge-jump', time() - 60);
    milestone('clock', time() - 30 * 86400);
    run_purge('web');
    assert_true($exists('purge-jump'), 'the purge holds back');
    trust_clock(time());
    run_purge('web');
    assert_true(!$exists('purge-jump'), 'until somebody vouches for the time');
});

test('an owned secret leaves a headstone instead of a hole', function () use ($exists) {
    // Its creator has a list to look at: the row stays so that it can say what
    // became of the secret, stripped of the ciphertext.
    db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
        ->execute(['purge-owner', 'x', time()]);
    $owner = (int) db()->lastInsertId();
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires, owner_id) VALUES (?,?,?,?,?,?,?)')
        ->execute(['purge-possede', '{"ct":"SECRET"}', 0, 'hash', time() - 120, time() - 60, $owner]);

    purge_expired();

    assert_true($exists('purge-possede'), 'the row survives its expiry');
    $row = db()->query("SELECT payload, gone, gone_cause FROM pastes WHERE id='purge-possede'")->fetch();
    assert_eq('', $row['payload'], 'ciphertext wiped');
    assert_eq('expired', $row['gone_cause'], 'cause recorded');
    assert_true(is_int($row['gone']), 'date of disappearance recorded');
});

// ---------------------------------------------------------------------------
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

// ---------------------------------------------------------------------------
group('Claiming a single-use secret — claim_burned()');

test('the first caller wins and the others are told nothing is left', function () {
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires, owner_id) VALUES (?,?,?,?,?,?,?)')
        ->execute(['claim-possede', '{"ct":"X"}', 1, 'h', time(), null, 1]);

    assert_true(claim_burned('claim-possede'), 'the first claim succeeds');
    assert_true(!claim_burned('claim-possede'), 'the second finds nothing to claim');
    assert_true(!claim_burned('claim-possede'), 'and so does every one after it');

    $row = db()->query("SELECT payload, gone_cause FROM pastes WHERE id='claim-possede'")->fetch();
    assert_eq('', $row['payload'], 'the ciphertext is gone with the first claim');
    assert_eq('burned', $row['gone_cause'], 'and the cause is recorded once');
});

test('a secret nobody owns is claimed by removing it', function () {
    db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, expires) VALUES (?,?,?,?,?,?)')
        ->execute(['claim-orphelin', '{"ct":"X"}', 1, 'h', time(), null]);

    assert_true(claim_burned('claim-orphelin'), 'the first claim succeeds');
    assert_true(!claim_burned('claim-orphelin'), 'the row is gone, so nothing is left to claim');
    $left = db()->query("SELECT COUNT(*) FROM pastes WHERE id='claim-orphelin'")->fetchColumn();
    assert_eq(0, (int) $left, 'removed outright, having no list to appear in');
});

test('an identifier that does not exist is claimed by nobody', function () {
    assert_true(!claim_burned('claim-inexistant'), 'no row, no claim');
});

test('a spent secret cannot be claimed again once its owner is gone', function () {
    // What a second reader meets when the account is deleted between the two.
    [$id] = create_paste('{"ct":"X"}', 1, false, null, null);
    db()->prepare('UPDATE pastes SET gone = ? WHERE id = ?')->execute([time(), $id]);
    assert_true(!claim_burned($id), 'refused');
});

group('A number of reads — read_limit() / claim_read()');

test('what a request asks for is a number, no limit, or a mistake', function () {
    foreach ([[false, null, null], [true, null, 1], [true, 1, 1], [false, 1, 1], [false, 3, 3], [false, 100, 100]] as [$burn, $reads, $limit]) {
        assert_eq($limit, read_limit($burn, $reads), json_encode([$burn, $reads]));
    }
    foreach ([[false, 0], [false, -1], [false, 101], [false, '3'], [false, 2.0], [false, true], [false, []], [true, 2]] as [$burn, $reads]) {
        assert_eq(false, read_limit($burn, $reads), 'refused: ' . json_encode([$burn, $reads]));
    }
});

test('each reading takes one, and the last destroys the secret', function () {
    [$id] = create_paste('{"ct":"X"}', 3, false, null, 1);
    $row = static fn () => db()->query('SELECT payload, burn, reads_left, gone_cause FROM pastes WHERE id = ' . db()->quote($id))->fetch();
    assert_eq([2, 1], [claim_read($id), claim_read($id)], 'counted down');
    assert_eq(['{"ct":"X"}', 0, null], [$row()['payload'], $row()['burn'], $row()['gone_cause']], 'still there');
    assert_eq(0, claim_read($id), 'the last one');
    assert_eq(['', 'burned'], [$row()['payload'], $row()['gone_cause']], 'destroyed by it');
    assert_eq(null, claim_read($id), 'nothing after that');
});

test('a single reading is the single-use secret there has always been', function () {
    [$id] = create_paste('{"ct":"X"}', 1, false, null, 1);
    $row = db()->query('SELECT burn, reads_left FROM pastes WHERE id = ' . db()->quote($id))->fetch();
    assert_eq([1, null], [$row['burn'], $row['reads_left']], 'kept as one');
});

test('a secret deleted or expired in the meantime has no reading left to take', function () {
    [$id] = create_paste('{"ct":"X"}', 3, false, null, 1);
    entomb($id, 'deleted');
    assert_eq(null, claim_read($id), 'refused');
    assert_eq(null, claim_read('claim-inexistant'), 'and so is one that never existed');
});
