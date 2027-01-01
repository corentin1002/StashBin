<?php
// One creator's list, out of everybody else's reach.
declare(strict_types=1);

group('The inventory belongs to its owner alone');

// A second account, to make sure that the list is partitioned rather than
// merely filtered on screen.
$intruderName = 'intrus-inventaire';
$intruderPass = 'motdepasseintrus';
db()->prepare('DELETE FROM users WHERE username = ?')->execute([$intruderName]);
db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
    ->execute([$intruderName, password_hash($intruderPass, PASSWORD_DEFAULT), time()]);

$intruder = new Http($base);
$intruder->login($intruderName, $intruderPass);

test('the inventory demands a session', function () use ($base) {
    $anon = new Http($base);
    $res = $anon->get('/secrets.php');
    assert_eq(302, $res->status, 'anonymous visitor turned away');
    assert_contains('login.php', (string) $res->header('Location'), 'sent to sign in');
});

test('a signed-in user sees their own secrets and nobody else\'s', function () use ($http, $token, $intruder) {
    // The identifier is all an entry carries, so it is what the partitioning
    // has to keep out of a stranger's page.
    $mine = $http->createSecret([], $token)->json()['id'];

    assert_contains($mine, $http->get('/secrets.php')->body, 'the owner finds their secret');
    assert_not_contains($mine, $intruder->get('/secrets.php')->body, 'somebody else does not');
});

test('a signed-in user cannot delete a secret that is not theirs', function () use ($http, $token, $intruder) {
    // Deleting from the list is the owner's right; the deletion token is the
    // token holder's. Holding neither grants nothing.
    $id = $http->createSecret([], $token)->json()['id'];

    $page = $intruder->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $intruder->post('/secrets.php', ['csrf' => $m[1] ?? '', 'id' => $id, 'action' => 'delete']);

    assert_eq(200, $http->get('/api.php?id=' . $id)->status, 'the secret is still readable');
    $gone = db()->query('SELECT gone FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(null, $gone, 'and still considered live');
});

test('a signed-in user cannot erase somebody else\'s history', function () use ($http, $token, $intruder) {
    $id = $http->createSecret([], $token)->json()['id'];
    db()->prepare("UPDATE pastes SET gone = ?, gone_cause = 'deleted' WHERE id = ?")->execute([time(), $id]);

    $page = $intruder->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $intruder->post('/secrets.php', ['csrf' => $m[1] ?? '', 'id' => $id, 'action' => 'forget']);

    $left = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(1, (int) $left, 'the entry stays in its owner\'s history');
});

test('clearing the history spares live secrets', function () use ($http, $token) {
    // The sweep takes away entries, never ciphertext: a secret still readable
    // has no business disappearing from the list that watches it.
    $alive = $http->createSecret(['expire' => '1m'], $token)->json()['id'];
    $spent = $http->createSecret(['burn' => true], $token)->json()['id'];
    $http->get('/api.php?id=' . $spent);

    $page = $http->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $http->post('/secrets.php', ['csrf' => $m[1] ?? '', 'action' => 'clear']);

    assert_eq(200, $http->get('/api.php?id=' . $alive)->status, 'the live secret is untouched');
    $left = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($alive))->fetchColumn();
    assert_eq(1, (int) $left, 'and still listed');
    $swept = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($spent))->fetchColumn();
    assert_eq(0, (int) $swept, 'the finished one is gone');
});

test('clearing one history leaves everybody else\'s alone', function () use ($http, $token, $intruder) {
    $mine = $http->createSecret([], $token)->json()['id'];
    db()->prepare("UPDATE pastes SET gone = ?, gone_cause = 'expired' WHERE id = ?")->execute([time(), $mine]);

    $page = $intruder->get('/secrets.php')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    $intruder->post('/secrets.php', ['csrf' => $m[1] ?? '', 'action' => 'clear']);

    $left = db()->query('SELECT COUNT(*) FROM pastes WHERE id = ' . db()->quote($mine))->fetchColumn();
    assert_eq(1, (int) $left, 'a stranger sweeping their own history clears none of mine');
});

test('the inventory never puts a ciphertext on the page', function () use ($http, $token) {
    // The list needs dates, states and one flag; the payload it has no use for.
    // Selecting it "just in case" would read hundreds of ciphertexts into
    // memory and put them one HTML mistake away from being displayed.
    $marker = 'Q0lQSEVSVEVYVEVOQ0xBSVI';
    $http->createSecret(['payload' => sealed_payload(['pwd' => 1, 'ct' => $marker])], $token);
    $page = $http->get('/secrets.php')->body;
    assert_not_contains($marker, $page, 'no ciphertext reaches the page');
    assert_contains('Mot de passe', $page, 'though the flag it carries is read');
});

test('the password badge is read whether the flag is a number or a boolean', function () use ($http, $token) {
    // The payload is opaque to the server: it stores what the caller sent and
    // gives it back unchanged. The browser writes 1 or 0, another client may
    // well write true — the bench's own smoke journey does — and the flag is
    // lifted out in SQL, where every engine reads a JSON boolean its own way.
    // MySQL returns the text "true" where SQLite returns 1: read literally,
    // the badge silently disappears for whoever wrote a boolean.
    // Looked for in the entry of that very secret: the page stops at fifty, so a
    // count over all of it depends on what the tests before have left.
    foreach ([[true, 1], [1, 1], [0, 0], [false, 0]] as [$flag, $shown]) {
        $id = $http->createSecret(['payload' => sealed_payload(['pwd' => $flag])], $token)->json()['id'];
        $page = $http->get('/secrets.php')->body;
        assert_eq(1, preg_match('~<article[^>]*"' . preg_quote($id, '~') . '".*?</article>~s', $page, $entry), 'in the list');
        assert_eq($shown, substr_count($entry[0], '>Mot de passe<'), 'badge for pwd = ' . var_export($flag, true));
    }
});

test('the inventory refuses a write without a CSRF token', function () use ($http, $token) {
    // The session cookie is SameSite=Lax, so another site can drive a POST at
    // top level: the token is what stops it.
    $id = $http->createSecret([], $token)->json()['id'];
    $http->post('/secrets.php', ['id' => $id, 'action' => 'delete']);
    $gone = db()->query('SELECT gone FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    assert_eq(null, $gone, 'nothing deleted without the token');
});

test('the access log records the address the server saw, not the one claimed', function () use ($http, $token) {
    // X-Forwarded-For is written by whoever sends the request: trusting it
    // would let a reader dictate what the log says about them.
    $id = $http->createSecret([], $token)->json()['id'];
    $http->request('GET', '/api.php?id=' . $id, null, ['X-Forwarded-For' => '203.0.113.66']);
    $ip = db()->query('SELECT ip FROM paste_reads WHERE paste_id = ' . db()->quote($id))->fetchColumn();
    assert_true($ip !== '203.0.113.66', 'the claimed address is not what gets recorded');
});

// ---------------------------------------------------------------------------
group('An inventory longer than a page');

// An account of its own, seeded directly: the entries the other tests left
// behind would make every count below a guess.
$librarianName = 'inventaire-long';
db()->prepare('DELETE FROM users WHERE username = ?')->execute([$librarianName]);
db()->prepare('INSERT INTO users (username, pass_hash, created) VALUES (?, ?, ?)')
    ->execute([$librarianName, password_hash('motdepasselong', PASSWORD_DEFAULT), time()]);
$librarianId = (int) db()->lastInsertId();
$perPage = config()['secrets_per_page'];
$insert = db()->prepare('INSERT INTO pastes (id, payload, burn, delete_hash, created, owner_id) VALUES (?, ?, 0, ?, ?, ?)');
// All in the same second: insertion order alone has to tell them apart.
for ($i = 1; $i <= $perPage + 2; $i++) {
    $insert->execute([sprintf('longlist%04d', $i), '{}', 'h', 1_700_000_000, $librarianId]);
}
$librarian = new Http($base);
$librarian->login($librarianName, 'motdepasselong');
$listed = static function (string $path) use ($librarian): array {
    preg_match_all('/<span class="ident"[^>]*>([^<]+)</', $librarian->get($path)->body, $m);
    return $m[1];
};

test('every entry appears on exactly one page, newest first', function () use ($listed, $perPage) {
    $first = $listed('/secrets.php');
    $second = $listed('/secrets.php?page=2');
    assert_eq($perPage, count($first), 'a full first page');
    assert_eq(['longlist0002', 'longlist0001'], $second, 'the oldest two on the second');
    assert_eq(sprintf('longlist%04d', $perPage + 2), $first[0], 'the newest heads the list');
    assert_eq([], array_intersect($first, $second), 'nothing shown twice');
});

test('a page number that makes no sense still shows entries', function () use ($listed, $perPage) {
    assert_eq(2, count($listed('/secrets.php?page=99')), 'past the end: the last page');
    foreach (['0', '-3', 'abc', '1e9999', ''] as $page) {
        assert_true(count($listed('/secrets.php?page=' . $page)) > 0, "\"$page\" shows a page");
    }
    assert_eq($perPage, count($listed('/secrets.php?page[]=2')), 'an array is no page number');
});

test('reads and accesses are attributed to the right entry', function () use ($librarian) {
    // Recent dates: the readers of old accesses are forgotten.
    $log = db()->prepare("INSERT INTO paste_reads (paste_id, at, outcome, ip, agent) VALUES (?, ?, ?, '192.0.2.1', ?)");
    $log->execute(['longlist0001', time() - 90, 'served', 'Agent-One']);
    $log->execute(['longlist0002', time() - 80, 'served', 'Agent-Two-A']);
    $log->execute(['longlist0002', time() - 70, 'served', 'Agent-Two-B']);
    $log->execute(['longlist0002', time() - 60, 'gone', 'Agent-Two-C']);

    [, $two, $one] = explode('<article', $librarian->get('/secrets.php?page=2')->body);
    assert_contains('Ouvert une fois', $one, 'one read');
    assert_contains('ne peut pas savoir si la personne a pu le lire', $one, 'which is all the server can tell');
    assert_contains('Agent-One', $one, 'its reader');
    assert_not_contains('Agent-Two', $one, 'and nobody else\'s');
    assert_contains('Ouvert 2 fois', $two, 'a replayed link is not a read');
    assert_true(strpos($two, 'Agent-Two-C') < strpos($two, 'Agent-Two-A'), 'latest access first');
});

test('a log flooded before it was capped is cut on display, for that entry alone', function () use ($librarian) {
    $max = config()['access_log_max'];
    db()->beginTransaction();
    $log = db()->prepare("INSERT INTO paste_reads (paste_id, at, outcome, agent) VALUES ('longlist0002', ?, 'gone', 'Flood')");
    for ($i = 0; $i < $max + 20; $i++) {
        $log->execute([time() + $i]);
    }
    db()->commit();
    $page = $librarian->get('/secrets.php?page=2')->body;
    assert_eq(10, substr_count($page, '>Flood<'), 'the latest ones at first');
    assert_contains('Agent-One', $page, 'the other entry keeps its own');
    assert_eq(1, preg_match('/href="([^"#]+)#s-longlist0002">Voir les (\d+) accès/', $page, $m), 'the rest is one link away');
    assert_eq((string) ($max + 23), $m[2], 'and counted');
    $whole = $librarian->get('/' . html_entity_decode($m[1]))->body;
    assert_eq($max, substr_count($whole, '>Flood<'), 'no more rows than the cap');
    assert_eq(1, preg_match_all('/<details class="row" name="entry" open>/', $whole), 'that entry alone is open');
});

test('the links between pages lead there, in the language being read', function () use ($librarian) {
    preg_match('/rel="next" href="([^"]+)"/', $librarian->get('/secrets.php?lang=en')->body, $m);
    $next = $librarian->get('/' . html_entity_decode($m[1] ?? ''))->body;
    assert_contains('longlist0001', $next, 'the older entries');
    assert_contains('<html lang="en">', $next, 'still in English');
    assert_eq(1, preg_match('/rel="prev" href="([^"]+)"/', $next, $m), 'and a way back');
    assert_contains('lang=en', $m[1], 'in English too');
    // The choice is remembered, and the tests that follow read French.
    $librarian->get('/secrets.php?lang=fr');
});

test('acting on an entry comes back to the page it was on', function () use ($librarian) {
    $page = $librarian->get('/secrets.php?page=2')->body;
    preg_match('/name="csrf" value="([^"]+)"/', $page, $m);
    assert_contains('action="secrets.php?page=2"', $page, 'the form knows its page');
    $res = $librarian->post('/secrets.php?page=2', ['csrf' => $m[1], 'id' => 'longlist0001', 'action' => 'delete']);
    assert_contains('page=2', (string) $res->header('Location'), 'sent back there');
    assert_contains('(1 terminés)', $librarian->get('/secrets.php')->body, 'and the sweep counts it from any page');
});

test('a live secret cannot be forgotten, only deleted', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    $http->submit('/secrets.php', ['id' => $id, 'action' => 'forget']);
    assert_eq(200, $http->get('/api.php?id=' . $id)->status, 'its link still works');
    assert_contains($id, $http->get('/secrets.php')->body, 'and its owner still sees it');
});

test('a secret whose time has passed is not listed as live', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    db()->exec('UPDATE pastes SET expires = ' . (time() - 10) . ' WHERE id = ' . db()->quote($id));
    preg_match('/<article class="([^"]+)" id="[^"]+" aria-label="' . $id . '">.*?<\/article>/s', $http->get('/secrets.php')->body, $m);
    assert_eq('secret gone', $m[1] ?? null, 'at rest');
    assert_contains('Expiré', $m[0], 'and said to have expired');
});

db()->prepare('DELETE FROM pastes WHERE owner_id = ?')->execute([$librarianId]);
db()->prepare('DELETE FROM users WHERE id = ?')->execute([$librarianId]);

test('a secret that expired is dated by its expiry, not by the purge', function () use ($http, $token) {
    $id = $http->createSecret(['expire' => '1h'], $token)->json()['id'];
    $expired = time() - 40 * 86400;
    db()->prepare('UPDATE pastes SET created = ?, expires = ? WHERE id = ?')->execute([time(), $expired, $id]);
    preg_match('/aria-label="' . $id . '".*?<\/article>/s', $http->get('/secrets.php')->body, $entry);
    assert_contains('Expiré le', $entry[0], 'says so');
    assert_contains('data-stamp="' . $expired . '"', $entry[0], 'the day it stopped opening');
});

test('a log that is full does not pass for an exact count', function () use ($http, $token) {
    $id = $http->createSecret([], $token)->json()['id'];
    $seed = db()->prepare("INSERT INTO paste_reads (paste_id, at, outcome, ip, agent) VALUES (?, ?, 'served', NULL, NULL)");
    $shown = static function () use ($http, $id): string {
        preg_match('/aria-label="' . $id . '".*?<\/article>/s', $http->get('/secrets.php')->body, $entry);
        return $entry[0];
    };
    $most = config()['access_log_max'];
    for ($i = 1; $i < $most; $i++) {
        $seed->execute([$id, time()]);
    }
    assert_contains('Ouvert ' . ($most - 1) . ' fois', $shown(), 'exact so far');
    $seed->execute([$id, time()]);
    assert_contains("Ouvert au moins $most fois", $shown(), 'then a minimum');
    assert_contains("garde les $most premiers", $shown(), 'and why');
});
