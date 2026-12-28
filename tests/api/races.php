<?php
// Several things happening to the same secrets at the same moment. SQLite writes
// one after the other; the database servers do not, and may cancel one.
declare(strict_types=1);

group('Collisions');

$owner = (int) db()->query('SELECT id FROM users WHERE username = ' . db()->quote($user))->fetchColumn();
// Runs these functions at once, several times each, and fails if one crashes.
$collide = static function (string $id, array $calls) use ($owner): array {
    $arguments = [];
    foreach ($calls as $call) {
        array_push($arguments, [$id, $owner, $call], [$id, $owner, $call], [$id, $owner, $call]);
    }
    return at_once('[, , , $id, $me, $call] = $argv; $me = (int) $me; $_SERVER["REMOTE_ADDR"] = "192.0.2.1";
        echo $call, ":", (int) match ($call) {
            "claim" => claim_burned($id), "delete" => delete_owned($me, $id), "forget" => forget_owned($me, $id),
            "clear" => clear_finished($me), "purge" => purge_expired(), "read" => record_read($id, "gone") ?? 0,
        };', $arguments);
};

test('a purge does not get in the way of whoever reads or deletes', function () use ($http, $token, $owner, $collide) {
    $expired = db()->prepare(
        "INSERT INTO pastes (id, payload, burn, delete_hash, created, expires, owner_id, pwd) VALUES (?, '{}', 0, 'x', ?, ?, ?, 0)"
    );
    foreach (range(1, 8) as $round) {
        foreach (['claim', 'delete'] as $call) {
            for ($i = 0; $i < 40; $i++) {
                $expired->execute([random_token(12), time() - 10, time() - 5, $owner]);
            }
            // After them, and with an end: that is where the purge meets it.
            $id = $http->createSecret(['burn' => true, 'expire' => '1h'], $token)->json()['id'];
            $said = array_count_values($collide($id, [$call, 'purge']));
            assert_eq([1, 2], [$said["$call:1"] ?? 0, $said["$call:0"] ?? 0], "one $call of three succeeds, round $round");
        }
    }
});

test('clearing the list while a dead link is opened costs nobody their answer', function () use ($http, $token, $owner, $collide) {
    foreach (range(1, 10) as $round) {
        $id = $http->createSecret([], $token)->json()['id'];
        delete_owned($owner, $id);
        $collide($id, ['read', $round % 2 === 0 ? 'forget' : 'clear']);
    }
});

test('what is stored is no longer than what was sent', function () use ($http, $token) {
    $text = str_repeat('é', 1000);
    $id = $http->createSecret(['payload' => ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 600000, 'pwd' => 0, 'ct' => $text]], $token)->json()['id'];
    $stmt = db()->prepare('SELECT payload FROM pastes WHERE id = ?');
    $stmt->execute([$id]);
    assert_contains($text, (string) $stmt->fetchColumn(), 'as it came, not escaped');
});
