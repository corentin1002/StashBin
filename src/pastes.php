<?php
// The life of a secret: accepted, read, claimed, deleted. The server only ever
// handles an opaque payload.
declare(strict_types=1);

// Everything a request that creates a secret may hold.
const CREATION_FIELDS = ['payload', 'secret', 'password', 'expire', 'expires_at', 'burn', 'max_reads', 'idempotency_key', 'link_proof'];

// The first field of a request that means nothing to us, or null. Shortened: it
// goes back in the answer.
function unknown_field(array $body): ?string
{
    foreach (array_keys($body) as $name) {
        if (!in_array($name, CREATION_FIELDS, true)) {
            return preg_replace('/^(.{40}).+$/su', '$1…', (string) $name);
        }
    }
    return null;
}

// Validates an expiry instant chosen by the creator, given as a Unix timestamp
// in seconds. Returns null when it cannot be used, which the caller turns into
// a 400: never a silently corrected value, since a secret outliving what its
// author asked for is the one mistake that matters here.
//
// The upper bound is the end of year 9999, which is what a date input can
// express — a guard against a mistyped year, not a policy: "never" is on offer
// in the list above it.
function custom_expiry(mixed $value, int $now): ?int
{
    // JSON integers arrive as int; a numeric string is accepted rather than
    // refused on a technicality, but "12abc" or a float is not.
    if (is_string($value) && preg_match('/^\d{1,12}$/D', $value)) {
        $value = (int) $value;
    }
    if (!is_int($value) || $value <= $now || $value > 253402300799) {
        return null;
    }
    return $value;
}

// Whether each field of a payload has the type the reader's browser needs. The
// server understands none of the values, but it can tell that no browser could
// decrypt them — and it is better said to the author now than discovered by the
// recipient.
//
// "iter" is bounded because it is work imposed on whoever opens the link.
function valid_payload(array $payload): bool
{
    foreach (['iv', 'salt', 'ct'] as $field) {
        if (!is_string($payload[$field])) {
            return false;
        }
    }
    // These six fields and no other: one more would be a way to tell the server
    // something about a content it must know nothing of.
    return count($payload) === 6
        && in_array($payload['v'], [1, 2, 3], true)
        && preg_match('/^[A-Za-z0-9_-]{16}$/D', $payload['iv']) === 1
        && preg_match('/^[A-Za-z0-9_-]{22}$/D', $payload['salt']) === 1
        // The tag of AES-GCM at least, and what comes before the text from "v": 2 on.
        && strlen($payload['ct']) >= ($payload['v'] === 1 ? 22 : 28)
        && strspn($payload['ct'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_') === strlen($payload['ct'])
        && is_int($payload['iter']) && $payload['iter'] >= 1 && $payload['iter'] <= 10_000_000
        && in_array($payload['pwd'], [0, 1, true, false], true);
}

// Whether this can be the identifier of a secret at all. Asked before any query:
// PostgreSQL fails on text that is not UTF-8 where the others find nothing.
function valid_paste_id(string $id): bool
{
    return preg_match('/^[A-Za-z0-9_-]{8,32}$/D', $id) === 1;
}

function find_paste(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM pastes WHERE id = ?');
    $stmt->execute([$id]);
    $paste = $stmt->fetch();
    // Releases the read transaction this statement holds open. Under WAL, a
    // connection still reading cannot take the write lock once another has
    // committed — it fails with "database is locked", and busy_timeout does
    // not retry that particular refusal. Every write that follows a read
    // depends on this line.
    $stmt->closeCursor();
    return $paste === false ? null : $paste;
}

// How many times a secret may be read, from what the request asks: null for no
// limit, false for what makes no sense. "burn" is the older way to ask for one.
function read_limit(bool $burn, mixed $reads): int|false|null
{
    if ($reads !== null && (!is_int($reads) || $reads < 1 || $reads > 100)) {
        return false;
    }
    if ($burn) {
        return $reads === null || $reads === 1 ? 1 : false;
    }
    return $reads;
}

// Stores a payload as it was received, already encoded. $reads is how many times
// it may be read, null for no limit.
//
// @return array{string,string} its identifier, and the token that deletes it
function create_paste(string $payload, ?int $reads, bool $password, ?int $expires, ?int $owner, ?string $key = null, ?string $proof = null): array
{
    [$id, $deleteToken] = $key === null ? [random_token(12), random_token(18)] : names_from_key($key, $owner);
    db()->prepare(
        'INSERT INTO pastes (id, payload, burn, delete_hash, created, expires, owner_id, pwd, reads_left, link_hash)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $id,
        $payload,
        $reads === 1 ? 1 : 0,
        hash('sha256', $deleteToken),
        time(),
        $expires,
        $owner,
        $password ? 1 : 0,
        $reads === 1 ? null : $reads,
        $proof === null ? null : hash('sha256', $proof),
    ]);
    return [$id, $deleteToken];
}

// The identifier and the deletion token of the secret sent with this key. Worked
// out rather than recorded, so there is nothing more to store, and hashed rather
// than taken as they come: whoever could choose an identifier could put another
// secret behind a link already handed out.
//
// @return array{string,string}
function names_from_key(string $key, ?int $owner): array
{
    $name = static fn (string $what, int $bytes): string => rtrim(strtr(base64_encode(
        substr(hash_hmac('sha256', "$what of " . ($owner ?? 'nobody'), $key, true), 0, $bytes)
    ), '+/', '-_'), '=');
    return [$name('identifier', 12), $name('deletion token', 18)];
}

// 32 bytes in base64url: a proof that one holds the link, as linkProof() in
// assets/js/link.js works it out from the key.
function valid_link_proof(mixed $proof): bool
{
    return is_string($proof) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $proof) === 1;
}

// Whether whoever asks for a secret holds its whole link: true, false, or null when
// they do not say. A secret stored without a proof asks for none.
function opens_link(array $paste, string $proof): ?bool
{
    if ($paste['link_hash'] === null) {
        return true;
    }
    return $proof === '' ? null : hash_equals($paste['link_hash'], hash('sha256', $proof));
}

function valid_idempotency_key(mixed $key): bool
{
    return is_string($key) && preg_match('/^[A-Za-z0-9_-]{22,64}$/D', $key) === 1;
}

// Creates a secret, or finds the one this very request already created: when the
// answer was lost on its way, whoever sends again gets the link they never saw.
// The insertion decides, not a check made before it: the first attempt may still
// be running. Null when the key has served for something else, or for a secret no
// longer there.
//
// @return array{id: string, delete_token: string, expires: ?int, max_reads: ?int}|null
function create_once(?string $key, string $payload, ?int $reads, bool $password, ?int $expires, ?int $owner, ?string $proof = null): ?array
{
    try {
        [$id, $deleteToken] = atomically(static fn (): array => create_paste($payload, $reads, $password, $expires, $owner, $key, $proof));
    } catch (PDOException $e) {
        if ($key === null || !is_duplicate($e)) {
            throw $e;
        }
        [$id, $deleteToken] = names_from_key($key, $owner);
        $paste = find_paste($id);
        if ($paste === null || $paste['gone'] !== null || $paste['payload'] !== $payload
            || $paste['link_hash'] !== ($proof === null ? null : hash('sha256', $proof))
            || ($paste['expires'] !== null && $paste['expires'] < time())
            || ($paste['burn'] ? 1 : $paste['reads_left']) !== $reads) {
            return null;
        }
        $expires = $paste['expires'];
    }
    return ['id' => $id, 'delete_token' => $deleteToken, 'expires' => $expires, 'max_reads' => $reads];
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
function claim_burned(string $id): bool
{
    return atomically(static function () use ($id): bool {
        $owned = db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = 'burned'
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
function claim_read(string $id): ?int
{
    return atomically(static function () use ($id): ?int {
        $one = db()->prepare('UPDATE pastes SET reads_left = reads_left - 1 WHERE id = ? AND gone IS NULL AND reads_left > 1');
        $one->execute([$id]);
        if ($one->rowCount() === 0) {
            return claim_burned($id) ? 0 : null;
        }
        // Ours: the row stays locked until the transaction ends.
        $left = db()->prepare('SELECT reads_left FROM pastes WHERE id = ?');
        $left->execute([$id]);
        $count = (int) $left->fetchColumn();
        $left->closeCursor();
        return $count;
    });
}

// Wipes the ciphertext but keeps the row, so that the creator's list can still
// say what became of the secret and when. A secret nobody owns has no list to
// appear in: it goes for good, and its access log with it.
//
// Idempotent: a secret already at rest keeps the cause that put it there.
function entomb(string $id, string $cause): void
{
    atomically(static function () use ($id, $cause): void {
        db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = ?
             WHERE id = ? AND gone IS NULL AND owner_id IS NOT NULL"
        )->execute([time(), $cause, $id]);
        db()->prepare('DELETE FROM pastes WHERE id = ? AND owner_id IS NULL')->execute([$id]);
    });
}

// Deletes a secret on the strength of the token its creator was handed. Returns
// "deleted", "not_found" or "bad_token".
function delete_by_token(string $id, string $token): string
{
    if (!valid_paste_id($id)) {
        return 'not_found';
    }
    $stmt = db()->prepare('SELECT delete_hash FROM pastes WHERE id = ? AND gone IS NULL');
    $stmt->execute([$id]);
    $hash = $stmt->fetchColumn();
    // See find_paste(): a statement left open would make the write below fail.
    $stmt->closeCursor();
    if ($hash === false) {
        return 'not_found';
    }
    if (!hash_equals($hash, hash('sha256', $token))) {
        return 'bad_token';
    }
    entomb($id, 'deleted');
    return 'deleted';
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
