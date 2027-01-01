<?php
// Tokens a program creates secrets with, in place of its owner's password.
declare(strict_types=1);

// Whether programs may create secrets at all. Off unless the setting is literally
// true: a mistake in the file, or a file from before it, must not open anything.
function api_open(array $config): bool
{
    return ($config['api'] ?? false) === true;
}

// Its name is what its owner recognises it by: it describes a program, and
// never a secret.
function valid_token_name(string $name): bool
{
    return preg_match('/^[^[:cntrl:]]{1,100}$/Du', $name) === 1;
}

// When a token chosen to last until this day stops working: at the end of it,
// in UTC. Null when no day was chosen, false for one that is wrong or past.
function token_expiry(string $day, int $now): int|false|null
{
    if ($day === '') {
        return null;
    }
    // A null byte would throw rather than fail.
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) !== 1) {
        return false;
    }
    $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$day 23:59:59", new DateTimeZone('UTC'));
    // PHP reads the 31st of February as a day of March: written back, it differs.
    return $end !== false && $end->format('Y-m-d') === $day && $end->getTimestamp() > $now
        ? $end->getTimestamp()
        : false;
}

// Issues a token and returns it, for the only time: its digest alone is kept.
// The prefix lets whoever finds one in a file know what it opens.
function create_token(int $user, string $name, ?int $expires): string
{
    $token = 'stash_' . random_token(32);
    db()->prepare('INSERT INTO api_tokens (user_id, token_hash, name, created, expires) VALUES (?, ?, ?, ?, ?)')
        ->execute([$user, hash('sha256', $token), $name, time(), $expires]);
    return $token;
}

// The account this token creates secrets for, or null. Unlike a password it
// cannot be guessed, so failures are not counted, and calls can be simultaneous.
//
// $unknown: the token is good, but the company cannot be asked about its owner.
function token_owner(string $token, ?bool &$unknown = null): ?array
{
    $stmt = db()->prepare(
        'SELECT t.id AS token_id, u.* FROM api_tokens t JOIN users u ON u.id = t.user_id
          WHERE t.token_hash = ? AND (t.expires IS NULL OR t.expires > ?) AND u.disabled = 0'
    );
    $stmt->execute([hash('sha256', $token), time()]);
    $owner = $stmt->fetch();
    $stmt->closeCursor();
    if ($owner === false || still_welcome($owner, $unknown) === null) {
        return null;
    }
    db()->prepare('UPDATE api_tokens SET last_used = ? WHERE id = ?')->execute([time(), $owner['token_id']]);
    return ['id' => (int) $owner['id']];
}

// Whether this account has tokens left to revoke: with the API closed, the menu
// leads to them for nothing else.
function has_tokens(int $user): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM api_tokens WHERE user_id = ?');
    $stmt->execute([$user]);
    return (int) $stmt->fetchColumn() > 0;
}

function list_tokens(int $user): array
{
    $stmt = db()->prepare(
        'SELECT id, name, created, expires, last_used FROM api_tokens WHERE user_id = ? ORDER BY created DESC, id DESC'
    );
    $stmt->execute([$user]);
    return array_map(static fn (array $row): array => [
        'id'        => (int) $row['id'],
        'name'      => $row['name'],
        'created'   => (int) $row['created'],
        'last_used' => $row['last_used'] === null ? null : (int) $row['last_used'],
        'expires'   => $row['expires'] === null ? null : (int) $row['expires'],
        'expired'   => $row['expires'] !== null && $row['expires'] <= time(),
    ], $stmt->fetchAll());
}

// Withdraws one of this account's tokens, and says whether there was one.
function revoke_token(int $user, int $id): bool
{
    $stmt = db()->prepare('DELETE FROM api_tokens WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $user]);
    return $stmt->rowCount() === 1;
}
