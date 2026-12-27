<?php
// Accounts that belong to the company's directory: opened at the first sign-in,
// and only for as long as the directory says so.
declare(strict_types=1);

function directory_enabled(): bool
{
    return auth_enabled() && ldap_settings(config()) !== null;
}

// Whether the directory decides who administers, rather than the users page.
function directory_names_admins(): bool
{
    return (ldap_settings(config())['admin_group'] ?? '') !== '';
}

// The account these credentials open according to the directory; null for none,
// false when there were too many failures.
//
// Everything that fails goes through the same steps, so that the time it takes
// does not tell who exists. $local is for a name that belongs to one of our own
// accounts: the directory is never asked about it, only kept as busy.
function directory_sign_in(string $typed, string $password, bool $local): array|false|null
{
    $settings = ldap_settings(config());
    $ldap = ldap_reader($settings);
    // Nobody has a name that could not be an account's. Active Directory would
    // stop reading one at a null byte, and find somebody else.
    $asked = $local || !valid_username($typed) ? random_token(16) : $typed;
    $person = ldap_person($ldap, $settings, ldap_by_login($settings, $asked));
    if ($person === null) {
        // Nobody, taken through all that follows for somebody: the groups, the
        // count and the password. Skipping any of it shows, to the millisecond.
        $nobody = 'cn=' . random_token(16) . ',' . $settings['base'];
        foreach (array_filter([$settings['group'], $settings['admin_group']]) as $group) {
            ldap_in_group($ldap, $settings, $group, $nobody, 'nobody');
        }
        claim_attempts([hash('sha256', $nobody) => (int) $settings['max_failures']]);
        ldap_password_opens($settings, $nobody, random_token(16));
        return null;
    }
    // Counted against the person rather than the name typed, which can be spelled
    // in many ways. Fewer than the directory itself allows: past its own limit
    // it locks the account, and a stranger could close everybody's.
    $attempt = claim_attempts([hash('sha256', 'directory:' . $person['id']) => (int) $settings['max_failures']]);
    if ($attempt === null) {
        return false;
    }
    try {
        $opens = ldap_password_opens($settings, $person['dn'], $password);
    } catch (DirectoryUnavailable $e) {
        release_login_attempt($attempt);
        throw $e;
    }
    if (!$opens) {
        return null;
    }
    release_login_attempt($attempt);
    return $person['member'] ? directory_account($person) : null;
}

// The account of somebody the directory vouches for, opened if need be. Null when
// it is disabled here, or when its name belongs to one of our own accounts.
function directory_account(array $person): ?array
{
    try {
        return atomically(static fn (): ?array => record_person($person));
    } catch (PDOException $e) {
        // Two first sign-ins at once: the other one has just opened it.
        if (!is_duplicate($e)) {
            throw $e;
        }
        return atomically(static fn (): ?array => record_person($person));
    }
}

function record_person(array $person): ?array
{
    // A write that changes nothing, before reading: SQLite refuses at once, and
    // without waiting, to let a transaction that began by reading write after
    // another one did. A page sends several requests, and all may check together.
    db()->prepare("UPDATE users SET verified = verified WHERE source = 'ldap' AND external_id = ?")
        ->execute([$person['id']]);
    $known = account_of_person($person['id']);
    $holder = db()->prepare('SELECT id, source FROM users WHERE username = ?');
    $holder->execute([$person['name']]);
    $other = $holder->fetch();
    $holder->closeCursor();
    $name = $person['name'];
    if ($other !== false && (int) $other['id'] !== (int) ($known['id'] ?? 0)) {
        if ($other['source'] === 'local') {
            if ($known === null) {
                error_log('StashBin: a local account already has the name of somebody in the directory; they cannot sign in.');
                return null;
            }
            $name = $known['username'];
        } else {
            // The name was given to somebody else since. Whoever had it keeps
            // their secrets, and nobody inherits them.
            db()->prepare('UPDATE users SET username = ? WHERE id = ?')
                ->execute([name_set_aside($name, (int) $other['id']), $other['id']]);
        }
    }
    if ($known === null) {
        db()->prepare(
            "INSERT INTO users (username, pass_hash, created, is_admin, source, external_id, verified)
             VALUES (?, ?, ?, ?, 'ldap', ?, ?)"
        )->execute([$name, directory_stamp($person), time(), $person['admin'] ? 1 : 0, $person['id'], time()]);
        return account_of_person($person['id']);
    }
    $admin = directory_names_admins() ? (int) $person['admin'] : (int) $known['is_admin'];
    db()->prepare('UPDATE users SET username = ?, pass_hash = ?, is_admin = ?, verified = ? WHERE id = ?')
        ->execute([$name, directory_stamp($person), $admin, time(), $known['id']]);
    if ($admin === 0 && (int) $known['is_admin'] === 1) {
        withdraw_invitations_of((int) $known['id']);
    }
    return (int) $known['disabled'] === 1 ? null : account_of_person($person['id']);
}

// Short enough to remain a name, without cutting a character in two.
function name_set_aside(string $name, int $id): string
{
    preg_match('/^.{0,160}/su', $name, $m);
    while (strlen($m[0]) > 160) {
        $m[0] = preg_replace('/.$/su', '', $m[0]);
    }
    return "$m[0]~$id";
}

function account_of_person(string $id): ?array
{
    $stmt = db()->prepare("SELECT * FROM users WHERE source = 'ldap' AND external_id = ?");
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    $stmt->closeCursor();
    return $user === false ? null : $user;
}

// What stands where a password hash would. No password matches it, and it moves
// when the one in the directory does, which closes the sessions opened under the
// old one just as it does for our own accounts.
function directory_stamp(array $person): string
{
    return 'directory:' . $person['stamp'];
}

// The account as the directory sees it now, or null when it is no longer
// welcome. Asked wherever a session or a token is used: neither ends by itself
// when somebody leaves the company.
//
// The directory is asked again once its last answer is old enough. While it is
// out of reach that answer holds, but not for ever.
function still_welcome(array $user): ?array
{
    if ($user['source'] === 'local') {
        return $user;
    }
    $settings = ldap_settings(config());
    if ($settings === null) {
        return null;
    }
    $age = time() - (int) $user['verified'];
    // An age below zero means the clock was set back: that answer proves nothing.
    if ($age >= 0 && $age < (int) $settings['recheck']) {
        return $user;
    }
    $trusted = $age >= 0 && $age < (int) $settings['grace'] ? $user : null;
    // One visitor a minute waits for a directory that does not answer, not all.
    $down = time() - (last_milestone('directory_down') ?? 0);
    if ($down >= 0 && $down < 60) {
        return $trusted;
    }
    try {
        $person = ldap_person(ldap_reader($settings), $settings, ldap_by_id($settings, $user['external_id']));
    } catch (DirectoryUnavailable $e) {
        error_log('StashBin: directory: ' . $e->getMessage());
        milestone('directory_down');
        return $trusted;
    }
    if ($person === null || !$person['member']) {
        close_access((int) $user['id']);
        return null;
    }
    return directory_account($person);
}

// Ends all that was opened by an account the directory no longer vouches for. It
// is not disabled: coming back to the directory is enough to sign in again.
function close_access(int $id): void
{
    atomically(static function () use ($id): void {
        db()->prepare('UPDATE users SET is_admin = 0, session_epoch = session_epoch + 1 WHERE id = ?')->execute([$id]);
        db()->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$id]);
        withdraw_invitations_of($id);
    });
}

// Hands one of our own accounts, with its secrets, over to somebody in the
// directory. Says what stands in the way, or null.
function link_account(int $id, string $typed): ?string
{
    $settings = ldap_settings(config());
    if ($settings === null) {
        return 'No directory is set up: see "ldap" in config.php.';
    }
    if (!is_local_account($id)) {
        return 'This account already belongs to the directory.';
    }
    $person = ldap_person(ldap_reader($settings), $settings, ldap_by_login($settings, $typed));
    if ($person === null) {
        return "Nobody in the directory answers to \"$typed\".";
    }
    if (account_of_person($person['id']) !== null) {
        return "\"$typed\" already has an account of their own here: delete it first.";
    }
    return atomically(static function () use ($id, $person): ?string {
        revoke_invitation($id);
        db()->prepare("UPDATE users SET source = 'ldap', external_id = ?, pass_hash = ?, verified = 0 WHERE id = ?")
            ->execute([$person['id'], directory_stamp($person), $id]);
        // Under the name the directory gives, as from the first sign-in on.
        record_person($person);
        return null;
    });
}

function unlink_account(int $id, string $password): void
{
    atomically(static function () use ($id, $password): void {
        set_password($id, $password);
        db()->prepare("UPDATE users SET source = 'local', external_id = NULL, verified = NULL WHERE id = ?")->execute([$id]);
    });
}

// For the administration page: "off", "ok", or what is wrong.
function directory_state(): string
{
    $settings = ldap_settings(config());
    if ($settings === null) {
        return 'off';
    }
    $problem = ldap_problem($settings);
    if ($problem !== null) {
        return $problem;
    }
    try {
        $ldap = ldap_reader($settings);
        // Nobody has this name; the point is to go through every question.
        ldap_person($ldap, $settings, ldap_by_login($settings, random_token(16)));
        foreach (array_filter([$settings['group'], $settings['admin_group']]) as $group) {
            ldap_in_group($ldap, $settings, $group, $settings['base'], random_token(16));
        }
    } catch (DirectoryUnavailable $e) {
        error_log('StashBin: directory: ' . $e->getMessage());
        return 'unreachable';
    }
    return local_admin_exists() ? 'ok' : 'no_local_admin';
}

// Somebody who can still get in when the directory does not answer.
function local_admin_exists(): bool
{
    return (int) db()->query(
        "SELECT COUNT(*) FROM users WHERE source = 'local' AND is_admin = 1 AND disabled = 0 AND pass_hash <> ''"
    )->fetchColumn() > 0;
}
