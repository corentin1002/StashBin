<?php
// Signing in with the password of the company's directory, and handing accounts over
// to it. What those accounts are, whoever vouches for them, is in src/company.php.
declare(strict_types=1);

// In bytes. Nobody has one this long, and it is far under what servers accept.
const LONGEST_PASSWORD = 1024;

function directory_enabled(): bool
{
    return auth_enabled() && ldap_settings(config()) !== null;
}

// The account these credentials open according to the directory; null for none,
// or how long to wait when there were too many failures: see sign_in().
//
// Everything that fails goes through the same steps, so that the time it takes
// does not tell who exists. $local is for a name that belongs to one of our own
// accounts: the directory is never asked about it, only kept as busy.
function directory_sign_in(string $typed, string $password, bool $local): array|int|null
{
    $settings = ldap_settings(config());
    // Servers hang up on an enormous one, which would pass for a breakdown: it goes the
    // way of a wrong one.
    if (strlen($password) > LONGEST_PASSWORD) {
        $password = random_token(16);
    }
    // "EXAMPLE\alice" is how Windows has people write it.
    if (in_array('sAMAccountName', $settings['login'], true) && preg_match('/^[^\\\\]+\\\\(.+)$/Ds', $typed, $m) === 1) {
        $typed = $m[1];
        $local = $local || local_hash($typed) !== null;
    }
    $ldap = reach('ldap', static fn () => ldap_reader($settings));
    // Nobody has a name that could not be an account's. Active Directory would
    // stop reading one at a null byte, and find somebody else.
    $asked = $local || !valid_username($typed) ? random_token(16) : $typed;
    try {
        $person = ldap_person($ldap, $settings, ldap_by_login($settings, $asked));
    } catch (RecordUnclear $e) {
        log_breakdown('ldap', $e);
        $person = null;
    }
    // Counted under the name typed, whether or not it is anybody's: being turned away
    // must not tell either. And against the person, who can be named in several ways.
    // Fewer than the directory itself allows: past its own limit it locks the account,
    // and a stranger could close everybody's.
    $buckets = [directory_name_bucket($settings, $typed), hash('sha256', 'directory:' . ($person['id'] ?? random_token(16)))];
    $attempt = claim_attempts(array_fill_keys($buckets, (int) $settings['max_failures']), ldap_failure_window($settings));
    if ($person === null) {
        // Nobody, taken through all that somebody is: the groups, the count and
        // the password. Skipping any of it shows, to the millisecond.
        $nobody = 'cn=' . random_token(16) . ',' . $settings['base'];
        foreach (array_filter([$settings['group'], $settings['admin_group']]) as $group) {
            ldap_in_group($ldap, $settings, $group, $nobody, 'nobody');
        }
    }
    if ($attempt === null) {
        return ldap_failure_window($settings);
    }
    try {
        $opens = ldap_password_opens($settings, $person['dn'] ?? $nobody, $password, $why);
    } catch (DirectoryUnavailable $e) {
        release_login_attempt($attempt);
        throw $e;
    }
    if (!$opens || $person === null) {
        // For the log alone: on the page, it would tell who exists, or that a stolen
        // password is right.
        if ($why !== null && $person !== null) {
            log_event("the directory turns \"{$person['name']}\" away: $why");
        }
        return null;
    }
    // All of them, unlike those of an address: the right password has just set the
    // directory's own count back to zero, and only its owner has it.
    db()->prepare('DELETE FROM login_attempts WHERE bucket IN (?, ?)')->execute($buckets);
    if (!$person['member']) {
        log_event("\"{$person['name']}\" gave the right password, but is not in the group, or has expired");
        return null;
    }
    return directory_account($person);
}

// What failures on a name count against. Active Directory knows people under two
// names, "alice" and "alice@example.org", which are one person: so are those of nobody.
function directory_name_bucket(array $settings, string $typed): string
{
    $name = in_array('userPrincipalName', $settings['login'] ?? [], true) ? explode('@', $typed)[0] : $typed;
    return hash('sha256', 'directory name:' . strtolower($name));
}

// For our own accounts, whose names are counted there like any other.
function forget_directory_failures(string $username): void
{
    db()->prepare('DELETE FROM login_attempts WHERE bucket = ?')
        ->execute([directory_name_bucket(ldap_settings(config()), $username)]);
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
    if (account_of_person($person['id'], 'ldap') !== null) {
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
        db()->prepare('DELETE FROM sso_grants WHERE user_id = ?')->execute([$id]);
        db()->prepare("UPDATE users SET source = 'local', external_id = NULL, verified = NULL, left_at = NULL WHERE id = ?")->execute([$id]);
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
        $ldap = reach('ldap', static fn () => ldap_reader($settings));
        // Nobody has this name; the point is to go through every question.
        ldap_person($ldap, $settings, ldap_by_login($settings, random_token(16)));
        foreach (array_filter([$settings['group'], $settings['admin_group']]) as $group) {
            if (!ldap_group_speaks($ldap, $settings, $group)) {
                return 'group';
            }
        }
    } catch (DirectoryUnavailable $e) {
        log_breakdown('ldap', $e);
        return 'unreachable';
    }
    return local_admin_exists() ? 'ok' : 'no_local_admin';
}
