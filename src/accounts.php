<?php
// Creating, listing, managing and deleting accounts.
declare(strict_types=1);

// The sign-in form trims what is typed, so a name with a space around it could
// never be entered again: callers trim first. HTTP Basic ends the name at the
// first colon, so one with a colon in it could never use the API. What cannot be
// seen, or passes for an ordinary space, could not be typed either, and would make
// two names look the same.
function valid_username(string $name): bool
{
    return $name !== '' && $name === trim($name) && strlen($name) <= 190
        && preg_match('/^(?: |[^\p{C}\p{Z}:])+$/Du', $name) === 1;
}

// The name as the account has it, for one typed with other capitals: nobody
// remembers which they chose. Null when none has it, or when two do and neither is
// written like this.
function known_username(string $typed): ?string
{
    if (str_contains($typed, "\0") || !preg_match('//u', $typed)) {
        return null;
    }
    $stmt = db()->prepare('SELECT username FROM users WHERE LOWER(username) = ? OR username = ?');
    $stmt->execute([strtolower($typed), $typed]);
    $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
    return in_array($typed, $names, true) ? $typed : (count($names) === 1 ? $names[0] : null);
}

// Creates an account and returns its identifier, or null when the name is taken,
// capitals aside.
// An empty hash opens nothing: the account waits for its invitation.
//
// The very first account is an administrator, or nobody would ever be one.
function create_account(string $username, string $passHash = '', bool $admin = false): ?int
{
    if (known_username($username) !== null) {
        return null;
    }
    $first = count_accounts() === 0;
    try {
        db()->prepare('INSERT INTO users (username, pass_hash, created, is_admin) VALUES (?, ?, ?, ?)')
            ->execute([$username, $passHash, time(), $admin || $first ? 1 : 0]);
    } catch (PDOException $e) {
        // Anything but the constraint on the name is the database itself, and
        // blaming the name would hide it.
        if (is_duplicate($e)) {
            return null;
        }
        throw $e;
    }
    return (int) db()->lastInsertId();
}

// Removes an account. What only its inventory could show goes with it: finished
// entries, and who read the rest. The links it handed out keep working, and nobody
// can delete those secrets any more, unless $secrets has them destroyed too.
function delete_account(int $id, bool $secrets = false): void
{
    atomically(static function () use ($id, $secrets): void {
        withdraw_invitations_of($id);
        db()->prepare('DELETE FROM paste_reads WHERE paste_id IN (SELECT id FROM pastes WHERE owner_id = ?)')
            ->execute([$id]);
        db()->prepare('DELETE FROM pastes WHERE owner_id = ?' . ($secrets ? '' : ' AND gone IS NOT NULL'))->execute([$id]);
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    });
}

// Changes an account, whoever asks: the rights of an administrator are checked by
// manage_account(), and bin/user.php has none to check. Says whether the action
// exists.
//
// Losing the administration, or the account, also withdraws the links that
// account issued. Closing it ends its sessions and its tokens for good.
function change_account(int $id, string $action): bool
{
    $change = [
        'promote' => 'is_admin = 1',
        'demote'  => 'is_admin = 0',
        'disable' => 'disabled = 1, session_epoch = session_epoch + 1,
                      invite_hash = NULL, invite_expires = NULL, invite_by = NULL',
        'enable'  => 'disabled = 0',
        'delete'  => null,
        'delete-all' => null,
    ];
    if (!array_key_exists($action, $change)) {
        return false;
    }
    if ($change[$action] === null) {
        delete_account($id, secrets: $action === 'delete-all');
        return true;
    }
    return atomically(static function () use ($id, $action, $change): bool {
        db()->prepare("UPDATE users SET $change[$action] WHERE id = ?")->execute([$id]);
        if ($action === 'demote' || $action === 'disable') {
            withdraw_invitations_of($id);
        }
        if ($action === 'disable') {
            db()->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$id]);
        }
        return true;
    });
}

// Runs $act if $actor is an administrator and $target somebody else's account;
// null otherwise.
//
// Never on their own account: whoever acts is an administrator and stays one, so
// there is always one left without anything having to be counted.
function as_administrator(int $actor, int $target, callable $act): mixed
{
    if ($actor === $target) {
        return null;
    }
    return atomically(static function () use ($actor, $target, $act): mixed {
        // A write that changes nothing, to hold both rows before reading them:
        // two administrators demoting each other at the same moment would
        // otherwise both be entitled to, and leave none.
        db()->prepare('UPDATE users SET is_admin = is_admin WHERE id IN (?, ?)')->execute([$actor, $target]);
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM users WHERE id = ? OR (id = ? AND is_admin = 1 AND disabled = 0)'
        );
        $stmt->execute([$target, $actor]);
        $entitled = (int) $stmt->fetchColumn() === 2;
        $stmt->closeCursor();
        return $entitled ? $act() : null;
    });
}

// Carries out what an administrator asked about somebody else's account, and
// says whether anything was done.
function manage_account(int $actor, int $target, string $action): bool
{
    return as_administrator($actor, $target, static function () use ($target, $action): bool {
        // The directory would undo it at its next answer.
        if (in_array($action, ['promote', 'demote'], true) && company_names_admins(account_source($target))) {
            return false;
        }
        return change_account($target, $action);
    }) === true;
}

// Issues a link for somebody else's account. Null when that cannot be done, a
// disabled account included: its link would open nothing. Nor for an account of
// the directory, whose password is not ours to choose.
function invite_account(int $actor, int $target): ?string
{
    return as_administrator($actor, $target, static function () use ($actor, $target): ?string {
        $stmt = db()->prepare("SELECT COUNT(*) FROM users WHERE id = ? AND disabled = 0 AND source = 'local'");
        $stmt->execute([$target]);
        $open = (int) $stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        return !$open ? null : issue_invitation($target, $actor);
    });
}

// "local", or who answers for it: see src/company.php. Empty for no account.
function account_source(int $id): string
{
    $stmt = db()->prepare('SELECT source FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (string) $stmt->fetchColumn();
}

function is_local_account(int $id): bool
{
    return account_source($id) === 'local';
}

// How many secrets of each account can still be read, and how many of these never
// expire, by account.
//
// @return array<int,array{live:int,endless:int}>
function readable_secrets(?int $owner = null): array
{
    $stmt = db()->prepare(
        'SELECT owner_id, COUNT(*) AS live, SUM(CASE WHEN expires IS NULL THEN 1 ELSE 0 END) AS endless
           FROM pastes WHERE owner_id IS NOT NULL AND gone IS NULL AND (expires IS NULL OR expires >= ?)'
        . ($owner === null ? '' : ' AND owner_id = ?') . ' GROUP BY owner_id'
    );
    $stmt->execute($owner === null ? [time()] : [time(), $owner]);
    $counts = [];
    foreach ($stmt->fetchAll() as $row) {
        $counts[(int) $row['owner_id']] = ['live' => (int) $row['live'], 'endless' => (int) $row['endless']];
    }
    return $counts;
}

// The accounts waiting on a link this one issued, which stops working with its rights.
//
// @return list<string>
function invited_by(int $issuer): array
{
    $stmt = db()->prepare('SELECT username FROM users WHERE invite_by = ? AND invite_expires >= ? ORDER BY username');
    $stmt->execute([$issuer, time()]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function account_name(int $id): ?string
{
    $stmt = db()->prepare('SELECT username FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $name = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $name === false ? null : $name;
}

function count_accounts(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

// Every account, with how many secrets it has — and nothing else about them:
// which ones, and who read them, is their owner's business.
function list_accounts(): array
{
    $totals = [];
    foreach (db()->query(
        'SELECT owner_id, COUNT(*) AS total FROM pastes WHERE owner_id IS NOT NULL GROUP BY owner_id'
    )->fetchAll() as $row) {
        $totals[(int) $row['owner_id']] = (int) $row['total'];
    }
    $readable = readable_secrets();
    $programs = array_map('intval', db()->query('SELECT DISTINCT user_id FROM api_tokens')->fetchAll(PDO::FETCH_COLUMN));
    return array_map(static function (array $row) use ($totals, $readable, $programs): array {
        return [
            'id'         => (int) $row['id'],
            'username'   => $row['username'],
            'created'    => (int) $row['created'],
            'last_login' => $row['last_login'] === null ? null : (int) $row['last_login'],
            'admin'      => (int) $row['is_admin'] === 1,
            'disabled'   => (int) $row['disabled'] === 1,
            'source'     => $row['source'],
            'left'       => $row['left_at'] === null ? null : (int) $row['left_at'],
            // No password yet, and what became of the link to choose one.
            'pending'    => (int) $row['pending'] === 1,
            'invitation' => invitation_state($row['invite_expires'] === null ? null : (int) $row['invite_expires']),
            'total'      => $totals[(int) $row['id']] ?? 0,
            'live'       => $readable[(int) $row['id']]['live'] ?? 0,
            'endless'    => $readable[(int) $row['id']]['endless'] ?? 0,
            'tokens'     => in_array((int) $row['id'], $programs, true),
        ];
    }, db()->query(
        "SELECT id, username, created, is_admin, disabled, source, left_at, last_login, invite_expires,
                CASE WHEN pass_hash = '' THEN 1 ELSE 0 END AS pending
           FROM users ORDER BY LOWER(username), username"
    )->fetchAll());
}
