<?php
// A secret stored, found and deleted; reading.php has what happens when it
// is read. The server only ever handles an opaque payload.
declare(strict_types=1);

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
// secret behind a link already handed out. Only the holder of the key still can, once
// the first secret has left the database; they had the deletion token anyway.
//
// @return array{string,string}
function names_from_key(string $key, ?int $owner): array
{
    $name = static fn (string $what, int $bytes): string
        => to_base64url(substr(hash_hmac('sha256', "$what of " . ($owner ?? 'nobody'), $key, true), 0, $bytes));
    return [$name('identifier', 12), $name('deletion token', 18)];
}

// 32 bytes in base64url: a proof that one holds the link, as linkProof() in
// assets/js/link.js works it out from the key.
function valid_link_proof(mixed $proof): bool
{
    return is_string($proof) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $proof) === 1;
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

// Wipes the ciphertext but keeps the row, so that the creator's list can still
// say what became of the secret and when. A secret nobody owns has no list to
// appear in: it goes for good, and its access log with it.
//
// Idempotent: a secret already at rest keeps the cause that put it there.
function entomb(string $id, string $cause): void
{
    atomically(static function () use ($id, $cause): void {
        db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = ?, reading_hash = NULL, reading_until = NULL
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
    // One being read is still there to delete.
    $stmt = db()->prepare('SELECT delete_hash FROM pastes WHERE id = ? AND (gone IS NULL OR reading_hash IS NOT NULL)');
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
    finish_reading($id);
    return 'deleted';
}
