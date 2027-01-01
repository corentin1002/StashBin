<?php
// A creator's own list of secrets, and what they may do from it.
//
// Ownership is checked inside every statement rather than before it, so that an
// identifier belonging to somebody else simply matches nothing.
declare(strict_types=1);

// Deleting from the list is the owner's right, whereas the deletion link is the
// token holder's: neither grants the other.
function delete_owned(int $owner, string $id): bool
{
    if (!valid_paste_id($id)) {
        return false;
    }
    return atomically(static function () use ($owner, $id): bool {
        $stmt = db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = 'deleted', reading_hash = NULL, reading_until = NULL
             WHERE id = ? AND owner_id = ? AND gone IS NULL"
        );
        $stmt->execute([time(), $id, $owner]);
        return $stmt->rowCount() > 0;
    });
}

// Only an entry already at rest: forgetting a live secret would leave its link
// working with nobody left to see what became of it.
function forget_owned(int $owner, string $id): bool
{
    if (!valid_paste_id($id)) {
        return false;
    }
    return atomically(static function () use ($owner, $id): bool {
        $stmt = db()->prepare('DELETE FROM pastes WHERE id = ? AND owner_id = ? AND gone IS NOT NULL');
        $stmt->execute([$id, $owner]);
        return $stmt->rowCount() > 0;
    });
}

// Everything that is already at rest, whatever put it there. Live secrets are
// protected by the same condition as above: no ciphertext is destroyed here,
// only entries whose secret is already gone.
function clear_finished(int $owner): int
{
    return atomically(static function () use ($owner): int {
        $stmt = db()->prepare('DELETE FROM pastes WHERE owner_id = ? AND gone IS NOT NULL');
        $stmt->execute([$owner]);
        return $stmt->rowCount();
    });
}

// @return array{total:int,finished:int} "finished" being those whose secret is
// gone: expired, deleted or read once
function count_owned(int $owner): array
{
    $stmt = db()->prepare('SELECT COUNT(*) AS total, COUNT(gone) AS finished FROM pastes WHERE owner_id = ?');
    $stmt->execute([$owner]);
    $counts = $stmt->fetch();
    $stmt->closeCursor();
    return array_map('intval', $counts);
}

// Columns named one by one rather than "*": the payload is the one thing the
// inventory has no use for. "pwd" repeats a flag the payload carries in the
// clear — the reader has to be told before being asked for a password. Lifting
// it out of there meant reading every ciphertext to draw a list of dates; the
// copy says nothing more, and is wiped along with the payload.
//
// Bound as numbers rather than passed to execute(), which hands every parameter
// over as text: quoted, a LIMIT is a syntax error on MySQL.
function list_owned(int $owner, int $page, int $perPage): array
{
    $stmt = db()->prepare(
        'SELECT id, burn, created, expires, gone, gone_cause, pwd, reads_left FROM pastes
          WHERE owner_id = ?
          ORDER BY created DESC, ' . sql('sequence') . ' DESC
          LIMIT ? OFFSET ?'
    );
    $stmt->bindValue(1, $owner, PDO::PARAM_INT);
    $stmt->bindValue(2, $perPage, PDO::PARAM_INT);
    $stmt->bindValue(3, ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

// Everything known about the accesses to these secrets, in two queries rather
// than one per secret: over a network, those add up.
//
// @param list<string> $ids
// @return array{array<string,int>,array<string,list<array>>} times each was
// read, and its latest accesses
function accesses_of(array $ids): array
{
    if ($ids === []) {
        return [[], []];
    }
    $marks = implode(', ', array_fill(0, count($ids), '?'));

    // Only served reads count towards "read n times": a replayed link that
    // found nothing is an event of its own, and it belongs in the log.
    //
    // "read_count" rather than "reads": MariaDB reserves that word, and a query
    // is not worth quoting identifiers over.
    $stmt = db()->prepare(
        "SELECT paste_id, COUNT(*) AS read_count FROM paste_reads
          WHERE outcome = 'served' AND paste_id IN ($marks) GROUP BY paste_id"
    );
    $stmt->execute($ids);
    $readCounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    // Bounded like the writing side, and for databases written before it was:
    // an entry flooded by a stranger must not turn its owner's page into a
    // thousand rows of their user agent.
    $stmt = db()->prepare(
        "SELECT paste_id, at, outcome, ip, agent FROM (
             SELECT paste_id, at, outcome, ip, agent, id,
                    ROW_NUMBER() OVER (PARTITION BY paste_id ORDER BY at DESC, id DESC) AS place
               FROM paste_reads WHERE paste_id IN ($marks)
         ) AS ranked
          WHERE place <= " . sql('integer', '?') . '
          ORDER BY at DESC, id DESC'
    );
    $stmt->execute([...$ids, config()['access_log_max']]);
    $accesses = [];
    foreach ($stmt->fetchAll() as $access) {
        $accesses[$access['paste_id']][] = $access;
    }
    return [$readCounts, $accesses];
}
