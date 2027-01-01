<?php
// Passwords and invitations: checking them, choosing them, and slowing down
// whoever tries to guess them.
declare(strict_types=1);

// What a failed sign-in counts against, and how many each may accumulate.
//
// The address stops one machine guessing; the account stops many machines
// sharing the work. The second allowance is the larger one on purpose: it can
// be exhausted by a stranger, and locking somebody out must cost more than
// mistyping a password does.
//
// Hashed, because people type their password into the username field: what lands
// there has no business sitting in a table. An IPv6 client owns a whole /64 and
// can change address at will, so the network is what is counted — except for an
// IPv4 address written the IPv6 way, all of which share the same first half.
function login_buckets(string $username, ?string $ip): array
{
    $network = (string) $ip;
    $packed = $ip === null ? false : @inet_pton($ip);
    if ($packed !== false && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $network = (string) inet_ntop(substr($packed, 12));
    } elseif ($packed !== false && strlen($packed) === 16) {
        $network = bin2hex(substr($packed, 0, 8));
    }
    return [
        hash('sha256', 'address:' . $network) => (int) (config()['login_max_failures'] ?? 10),
        hash('sha256', 'account:' . $username) => (int) (config()['login_max_failures_account'] ?? 50),
    ];
}

function login_window(): int
{
    return (int) (config()['login_window'] ?? 900);
}

// Counts an attempt before the password is looked at, and returns null when it
// is one too many. Written first and counted second: checking first would let
// any number of simultaneous guesses through the same gap.
//
// An attempt that is refused takes its own rows back, so that knocking on a
// closed door does not keep it closed.
//
// $window is how long a failure counts there, in seconds. Rows are kept for the
// longest one in use, and each count looks at its own.
//
// @param array<string,int> $buckets see login_buckets()
function claim_attempts(array $buckets, ?int $window = null): ?array
{
    $now = time();
    $window ??= login_window();
    $directory = ldap_settings(config());
    $longest = max($window, login_window(), $directory === null ? 0 : ldap_failure_window($directory));
    db()->prepare('DELETE FROM login_attempts WHERE at <= ?')->execute([$now - $longest]);

    $insert = db()->prepare('INSERT INTO login_attempts (bucket, at) VALUES (?, ?)');
    $count = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE bucket = ? AND at > ?');
    $claimed = [];
    foreach ($buckets as $bucket => $max) {
        $insert->execute([$bucket, $now]);
        $claimed[] = (int) db()->lastInsertId();
        $count->execute([$bucket, $now - $window]);
        $total = (int) $count->fetchColumn();
        $count->closeCursor();
        if ($total > $max) {
            release_login_attempt($claimed);
            return null;
        }
    }
    return $claimed;
}

// Takes back the rows of one attempt — one that succeeded, or was refused. The
// failures that came before stay: forgiving them would let anyone with an
// account of their own reset the count between two guesses at somebody else's.
function release_login_attempt(array $claimed): void
{
    $delete = db()->prepare('DELETE FROM login_attempts WHERE id = ?');
    foreach ($claimed as $id) {
        $delete->execute([$id]);
    }
}

// Returns the account these credentials open, or null.
//
// An unknown name costs one hash too. Answering at once would tell existing
// accounts from imaginary ones by the clock, however identical the message.
function verify_credentials(string $username, string $password): ?array
{
    // No account has a name like that, but PostgreSQL would refuse the question,
    // or stop reading at the null byte and find somebody else.
    if (str_contains($username, "\0") || !preg_match('//u', $username)) {
        $username = '';
    }
    $stmt = db()->prepare(
        "SELECT id, username, pass_hash, disabled, session_epoch FROM users WHERE username = ? AND source = 'local'"
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    $stmt->closeCursor();
    // An account still waiting for its invitation to be used has no hash at all,
    // and would answer as fast as an unknown one used to.
    if (!$user || $user['pass_hash'] === '') {
        password_hash('nobody', PASSWORD_DEFAULT);
        return null;
    }
    // Looked at after the password, and answered like a wrong one: only its
    // owner could tell a disabled account from any other, and they are the one
    // person who already knows.
    if (!password_verify($password, $user['pass_hash']) || (int) $user['disabled'] === 1) {
        return null;
    }
    // PHP raises the default cost over time. An account left at an older one
    // answers faster than an unknown name does, which says it exists; this is
    // the only moment its password is at hand to be hashed again.
    if (password_needs_rehash($user['pass_hash'], PASSWORD_DEFAULT)) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ? AND pass_hash = ?');
        $stmt->execute([$hash, $user['id'], $user['pass_hash']]);
        // The hash moved in the meantime: another sign-in renewed it, or the
        // password was changed. Writing over it would bring the old one back,
        // so the question is asked again of whatever is there now.
        if ($stmt->rowCount() !== 1) {
            return verify_credentials($username, $password);
        }
        $user['pass_hash'] = $hash;
    }
    return $user;
}

function is_local_name(string $username): bool
{
    if (str_contains($username, "\0") || !preg_match('//u', $username)) {
        return false;
    }
    $stmt = db()->prepare("SELECT COUNT(*) FROM users WHERE username = ? AND source = 'local'");
    $stmt->execute([$username]);
    return (int) $stmt->fetchColumn() > 0;
}

// The account these credentials open, or null when they open none. A number when
// too many attempts have failed lately to look at them at all: how long until all
// of those are forgotten, in seconds. Every way in goes through here, so that
// guessing is counted once, wherever it is tried.
//
// Throws DirectoryUnavailable when the answer is the directory's to give, and it
// gives none.
function sign_in(string $username, string $password): array|int|null
{
    $username = trim($username);
    $attempt = claim_attempts(login_buckets($username, client_ip()));
    if ($attempt === null) {
        header('Retry-After: ' . login_window());
        return login_window();
    }
    $user = verify_credentials($username, $password);
    // Our own accounts come first and are never looked for in the directory:
    // nobody there can take one over by having its name.
    if ($user === null && directory_enabled()) {
        try {
            $user = directory_sign_in($username, $password, is_local_name($username));
        } catch (DirectoryUnavailable $e) {
            release_login_attempt($attempt);
            throw $e;
        }
    }
    if ($user !== null) {
        release_login_attempt($attempt);
    }
    if (is_int($user)) {
        header("Retry-After: $user");
    } elseif ($user !== null) {
        note_login((int) $user['id']);
    }
    return $user;
}

// What is wrong with a password somebody chose, or null. The upper bound is
// bcrypt's own: it ignores what comes after 72 bytes, and a password half of
// which does nothing is not the one its owner thinks they have.
function password_problem(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'password_short';
    }
    return strlen($password) > 72 || str_contains($password, "\0") ? 'password_long' : null;
}

// Sets a password, and withdraws any invitation still out: a link that could
// replace the password just chosen must not outlive that choice.
function set_password(int $id, string $password): string
{
    $hash = password_hash($password, PASSWORD_DEFAULT);
    db()->prepare('UPDATE users SET pass_hash = ?, invite_hash = NULL, invite_expires = NULL, invite_by = NULL WHERE id = ?')
        ->execute([$hash, $id]);
    return $hash;
}

function invitation_hours(): int
{
    return max(1, (int) (config()['invitation_hours'] ?? 72));
}

// Hands out the token that lets somebody choose the password of this account:
// their first one, or a new one. Only the last token issued works, and only its
// digest is kept. The current password stays valid until the token is used.
//
// $by is the administrator who asked for it: see withdraw_invitations_of().
function issue_invitation(int $id, ?int $by = null): string
{
    $token = random_token(24);
    db()->prepare('UPDATE users SET invite_hash = ?, invite_expires = ?, invite_by = ? WHERE id = ?')
        ->execute([hash('sha256', $token), time() + invitation_hours() * 3600, $by, $id]);
    return $token;
}

// Cancels the link of an account, and says whether there was one. The account
// and its current password, if it has one, are left alone.
function revoke_invitation(int $id): bool
{
    $stmt = db()->prepare(
        'UPDATE users SET invite_hash = NULL, invite_expires = NULL, invite_by = NULL WHERE id = ? AND invite_hash IS NOT NULL'
    );
    $stmt->execute([$id]);
    return $stmt->rowCount() === 1;
}

// Cancels every link this account issued and that nobody used yet. An
// administrator knows the links they handed out: one who is no longer trusted
// could otherwise use them to take over another account, and come back.
function withdraw_invitations_of(int $issuer): void
{
    db()->prepare('UPDATE users SET invite_hash = NULL, invite_expires = NULL, invite_by = NULL WHERE invite_by = ?')
        ->execute([$issuer]);
}

// "live", "lapsed", or "none" when there is no link at all.
function invitation_state(?int $expires): string
{
    return $expires === null ? 'none' : ($expires >= time() ? 'live' : 'lapsed');
}

// The links still usable, and the accounts that cannot be signed in to without
// one. A reset link that expired is neither: the old password still works.
function list_invitations(): array
{
    $stmt = db()->prepare(
        "SELECT id, username, disabled, invite_expires, CASE WHEN pass_hash = '' THEN 1 ELSE 0 END AS pending
           FROM users WHERE pass_hash = '' OR invite_expires >= ? ORDER BY username"
    );
    $stmt->execute([time()]);
    return array_map(static function (array $row): array {
        $expires = $row['invite_expires'] === null ? null : (int) $row['invite_expires'];
        $disabled = (int) $row['disabled'] === 1;
        return [
            'id'       => (int) $row['id'],
            'username' => $row['username'],
            'pending'  => (int) $row['pending'] === 1,
            'disabled' => $disabled,
            'expires'  => $expires,
            // The link of a disabled account opens nothing, whatever its date.
            'state'    => $disabled ? 'disabled' : invitation_state($expires),
        ];
    }, $stmt->fetchAll());
}

// What makes a token good for something. Takes its digest, then the time.
const USABLE_INVITATION = 'invite_hash = ? AND invite_expires >= ? AND disabled = 0';

// Whether whoever issued a link still could. One of our own who no longer can had
// their links withdrawn on the spot; the company tells us of its own only when
// asked, and somebody who left does not come back to have the question asked.
function still_administrator(int $id): bool
{
    $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $issuer = $stmt->fetch();
    $stmt->closeCursor();
    $issuer = $issuer === false ? null : still_welcome($issuer);
    return $issuer !== null && (int) $issuer['is_admin'] === 1 && (int) $issuer['disabled'] === 0;
}

// The account a token opens, or null.
function find_invitation(string $token): ?array
{
    $stmt = db()->prepare(
        "SELECT username, invite_expires, invite_by, CASE WHEN pass_hash = '' THEN 1 ELSE 0 END AS pending
           FROM users WHERE " . USABLE_INVITATION
    );
    $stmt->execute([hash('sha256', $token), time()]);
    $row = $stmt->fetch();
    $stmt->closeCursor();
    if ($row !== false && $row['invite_by'] !== null && !still_administrator((int) $row['invite_by'])) {
        return null;
    }
    return $row === false ? null : [
        'username' => $row['username'],
        'pending'  => (int) $row['pending'] === 1,
        'expires'  => (int) $row['invite_expires'],
    ];
}

// Uses an invitation. Returns "accepted", "bad_invitation", or what is wrong
// with the password.
//
// The token is looked up before anything is hashed, since hashing is slow and
// anybody can call this; it is then spent by the write itself, so that two
// people holding the same link cannot both choose a password.
function accept_invitation(string $token, string $password): string
{
    if (find_invitation($token) === null) {
        return 'bad_invitation';
    }
    $problem = password_problem($password);
    if ($problem !== null) {
        return $problem;
    }
    $stmt = db()->prepare(
        'UPDATE users SET pass_hash = ?, invite_hash = NULL, invite_expires = NULL, invite_by = NULL WHERE ' . USABLE_INVITATION
    );
    $stmt->execute([password_hash($password, PASSWORD_DEFAULT), hash('sha256', $token), time()]);
    return $stmt->rowCount() === 1 ? 'accepted' : 'bad_invitation';
}

function note_login(int $id): void
{
    db()->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([time(), $id]);
}

// An unguessable value fit for a link.
function random_token(int $bytes): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}
