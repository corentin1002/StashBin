<?php
// Signing in with a name and a password, and slowing down whoever guesses them.
declare(strict_types=1);

// What a failed sign-in counts against, and how many each may accumulate.
//
// One address on one account is what guessing looks like, and has the smallest
// allowance. The address alone stops one machine trying every name; it is larger,
// since a whole office may share it, and a script left with an old password must not
// shut everybody out. The account alone stops many machines sharing the work; it can
// be exhausted by a stranger, and locking somebody out must cost more than mistyping
// a password does.
//
// What counts against an account goes with its password: once that is changed, by a
// link or otherwise, whoever had forgotten it can sign in at once.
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
    $account = $username . ':' . hash('sha256', local_hash($username) ?? '');
    return [
        hash('sha256', 'address:' . $network) => (int) (config()['login_max_failures_address'] ?? 50),
        hash('sha256', 'account:' . $account) => (int) (config()['login_max_failures_account'] ?? 50),
        hash('sha256', "both:$network:$account") => (int) (config()['login_max_failures'] ?? 10),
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

// The hash of the password of one of our own accounts, or null when none has this name.
function local_hash(string $username): ?string
{
    if (str_contains($username, "\0") || !preg_match('//u', $username)) {
        return null;
    }
    $stmt = db()->prepare("SELECT pass_hash FROM users WHERE username = ? AND source = 'local'");
    $stmt->execute([$username]);
    $hash = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $hash === false ? null : $hash;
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
    $username = known_username(trim($username)) ?? trim($username);
    $buckets = login_buckets($username, client_ip());
    $attempt = claim_attempts($buckets);
    if ($attempt === null) {
        log_lock($username, $buckets);
        header('Retry-After: ' . login_window());
        return login_window();
    }
    $user = verify_credentials($username, $password);
    // Our own accounts come first and are never looked for in the directory:
    // nobody there can take one over by having its name.
    if ($user === null && directory_enabled()) {
        try {
            $user = directory_sign_in($username, $password, local_hash($username) !== null);
        } catch (DirectoryUnavailable $e) {
            // The address is not to blame: a whole office tries again. The name still
            // counts, ours or not: the password of our own accounts was looked at, and
            // would otherwise be open to guessing for as long as this lasts.
            release_login_attempt([$attempt[0]]);
            throw $e;
        }
    }
    if ($user !== null) {
        release_login_attempt($attempt);
    }
    if (is_array($user) && directory_enabled()) {
        forget_directory_failures($username);
    }
    if (is_int($user)) {
        header("Retry-After: $user");
    } elseif ($user !== null) {
        note_login((int) $user['id']);
    } else {
        log_event('sign-in refused for ' . loggable_name($username) . ' from ' . (client_ip() ?? 'an unknown address')
            . (directory_enabled() && local_hash($username) !== null ? ', with an account created here: the directory is not asked about it' : ''));
    }
    return $user;
}

// Once for as long as failures count, for an account from an address, or for the
// address alone when the names are made up: whoever insists would fill the log.
function log_lock(string $username, array $buckets): void
{
    [$address, , $both] = array_keys($buckets);
    $mark = hash('sha256', 'logged:' . (known_username($username) === null ? $address : $both));
    if (claim_attempts([$mark => 1]) !== null) {
        log_event('too many failed sign-ins: ' . loggable_name($username) . ' is turned away from ' . (client_ip() ?? 'an unknown address'));
    }
}

// A name that belongs to nobody is not written down: people type their password there.
function loggable_name(string $username): string
{
    $known = known_username($username);
    return $known === null ? 'a name unknown here' : '"' . $known . '"';
}
