<?php
// A secret being read: who may, who gets it when several ask at once, and what is
// noted of it.
declare(strict_types=1);

// How long, in seconds, a reader can ask again for a secret that never reached them.
const READING_TIME = 600;

// Whether whoever asks for a secret holds its whole link: true, false, or null when
// they do not say. A secret stored without a proof asks for none.
function opens_link(array $paste, string $proof): ?bool
{
    if ($paste['link_hash'] === null) {
        return true;
    }
    return $proof === '' ? null : hash_equals($paste['link_hash'], hash('sha256', $proof));
}

// Claims a single-use secret for the request that is about to serve it, and
// says whether it won. Exactly one caller can: the write is the only atomic
// point in a request, so its row count — not a check performed earlier — is
// what decides.
//
// Reading the row, serving it, then destroying it looks equivalent and is not.
// The gap between the read and the destruction is a whole PHP request wide, and
// every reader arriving inside it sees a live secret: twenty simultaneous
// readers used to walk away with seventeen copies of a secret promised to one.
//
// With a reading token, the ciphertext stays for whoever holds that token, and for
// nobody else: see resumes_reading(). Without one, it goes at once.
function claim_burned(string $id, ?string $reading = null): bool
{
    return atomically(static function () use ($id, $reading): bool {
        if ($reading !== null) {
            $won = db()->prepare(
                "UPDATE pastes SET gone = ?, gone_cause = 'burned', reading_hash = ?, reading_until = ? WHERE id = ? AND gone IS NULL"
            );
            $won->execute([time(), hash('sha256', $reading), time() + READING_TIME, $id]);
            return $won->rowCount() === 1;
        }
        $owned = db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = 'burned', reading_hash = NULL, reading_until = NULL
             WHERE id = ? AND gone IS NULL AND owner_id IS NOT NULL"
        );
        $owned->execute([time(), $id]);
        if ($owned->rowCount() === 1) {
            return true;
        }
        // No owner: the row is removed outright, and the same reasoning applies —
        // whoever the DELETE reports as having removed it is the one reader.
        $orphan = db()->prepare('DELETE FROM pastes WHERE id = ? AND gone IS NULL AND owner_id IS NULL');
        $orphan->execute([$id]);
        return $orphan->rowCount() === 1;
    });
}

// Claims one reading of a secret that only allows so many, for the same reason
// and in the same way: twenty simultaneous readers of a secret with three left
// must be three to receive it. The last one destroys it.
//
// Returns how many are left afterwards, or null when there was none to take.
function claim_read(string $id, ?string $reading = null): ?int
{
    return atomically(static function () use ($id, $reading): ?int {
        $one = db()->prepare(
            'UPDATE pastes SET reads_left = reads_left - 1, reading_hash = ?, reading_until = ?
             WHERE id = ? AND gone IS NULL AND reads_left > 1'
        );
        $one->execute($reading === null ? [null, null, $id] : [hash('sha256', $reading), time() + READING_TIME, $id]);
        if ($one->rowCount() === 0) {
            return claim_burned($id, $reading) ? 0 : null;
        }
        // Ours: the row stays locked until the transaction ends.
        $left = db()->prepare('SELECT reads_left FROM pastes WHERE id = ?');
        $left->execute([$id]);
        $count = (int) $left->fetchColumn();
        $left->closeCursor();
        return $count;
    });
}

// What a page drew for itself, and sends each time it asks for the same secret: how
// it is recognised when the answer was lost on its way.
function reading_token(): ?string
{
    $token = $_SERVER['HTTP_X_READING'] ?? '';
    return preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1 ? $token : null;
}

// Whether this is a reading already claimed by whoever holds this token, asked for
// again in time. It is then served again, and counts for nothing more. The time is
// checked here, whenever the purge comes.
function resumes_reading(array $paste, ?string $reading): bool
{
    return $reading !== null && $paste['reading_hash'] !== null && $paste['payload'] !== ''
        && $paste['reading_until'] >= time()
        && hash_equals($paste['reading_hash'], hash('sha256', $reading));
}

// The reader has it: what was kept for them alone goes.
function finish_reading(string $id): void
{
    atomically(static function () use ($id): void {
        db()->prepare('DELETE FROM pastes WHERE id = ? AND gone IS NOT NULL AND owner_id IS NULL')->execute([$id]);
        db()->prepare("UPDATE pastes SET payload = '', pwd = 0 WHERE id = ? AND gone IS NOT NULL")->execute([$id]);
        db()->prepare('UPDATE pastes SET reading_hash = NULL, reading_until = NULL WHERE id = ?')->execute([$id]);
    });
}

// Records an access to a secret's payload: served, or already gone — a replayed
// link is precisely what the creator wants to know about. The probe that
// precedes a burn-after-reading confirmation is not an access and is not
// recorded.
//
// Nothing is written for a secret without an owner: nobody would ever read it.
// The INSERT ... SELECT makes that condition part of the write itself, so a
// vanished row cannot leave a dangling log entry behind.
// Bounded on purpose. Anyone holding a link can call the API, and each call
// used to write a row carrying 200 characters of their choosing — including on
// a secret long gone, since a replayed link is worth recording. Unbounded, that
// is a stranger filling the disk and burying the entries their owner cares
// about. The first accesses are the ones that answer "did they read it?", so
// the cap keeps those and drops the flood.
//
// Whatever becomes of this, the reader gets their answer: a single-use secret is
// already destroyed by the time it is written.
function record_read(string $id, string $outcome): void
{
    $entry = [time(), $outcome, client_ip(), client_agent(), $id, $id, config()['access_log_max']];
    try {
        atomically(static fn (): bool => db()->prepare(
            'INSERT INTO paste_reads (paste_id, at, outcome, ip, agent)
             SELECT id, ?, ?, ?, ? FROM pastes
              WHERE id = ? AND owner_id IS NOT NULL
                AND (SELECT COUNT(*) FROM paste_reads WHERE paste_id = ?) < ' . sql('integer', '?')
        )->execute($entry));
    } catch (PDOException $e) {
        // Most often, the secret was cleared from the list in the meantime.
        error_log('StashBin: an access was not recorded: ' . $e->getMessage());
    }
}
