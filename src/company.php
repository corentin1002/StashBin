<?php
// Accounts that belong to the company: opened at the first sign-in, and only for
// as long as it says so. "source" tells who answers for one: "ldap" for the
// directory (src/ldap.php), "sso" for the provider (src/sso.php).
declare(strict_types=1);

// Not asked: they could not be reached a moment ago.
class DirectoryResting extends DirectoryUnavailable
{
}

// The settings of whoever answers for an account; null for our own accounts, and
// for those nobody answers for any more.
function source_settings(string $source): ?array
{
    return match ($source) {
        'ldap' => ldap_settings(config()),
        'sso' => sso_settings(config()),
        default => null,
    };
}

// Whether the company decides who administers, rather than the users page.
function company_names_admins(string $source): bool
{
    return (source_settings($source)['admin_group'] ?? '') !== '';
}

// Connects to the directory or to the provider, unless that failed within the last
// minute: one visitor then waits for a server that does not answer, not all.
//
// Only for what no visitor has a hand in. A stranger able to make it fail would close
// the door to the whole company.
function reach(string $source, callable $connect): mixed
{
    $down = time() - (last_milestone(breakdown($source)) ?? 0);
    if ($down >= 0 && $down < 60) {
        throw new DirectoryResting('it did not answer a moment ago');
    }
    try {
        return $connect();
    } catch (DirectoryUnreachable $e) {
        milestone(breakdown($source));
        throw $e;
    }
}

function breakdown(string $source): string
{
    return $source === 'ldap' ? 'directory_down' : 'sso_down';
}

// Once for a breakdown, not for each visitor it turns away.
function log_breakdown(string $source, DirectoryUnavailable $e): void
{
    if (!$e instanceof DirectoryResting) {
        error_log('StashBin: ' . ($source === 'ldap' ? 'directory' : $source) . ': ' . $e->getMessage());
    }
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
    db()->prepare('UPDATE users SET verified = verified WHERE source = ? AND external_id = ?')
        ->execute([$person['source'], $person['id']]);
    $known = account_of_person($person['id'], $person['source']);
    $holder = db()->prepare('SELECT id, source FROM users WHERE username = ?');
    $holder->execute([$person['name']]);
    $other = $holder->fetch();
    $holder->closeCursor();
    $name = $person['name'];
    if ($other !== false && (int) $other['id'] !== (int) ($known['id'] ?? 0)) {
        if ($person['source'] === 'sso') {
            // Not a name anybody signs in with, and some providers let people
            // choose theirs: whoever has it here keeps it.
            $name = name_set_aside($name, substr($person['id'], 0, 6));
        } elseif ($other['source'] === 'local') {
            if ($known === null) {
                log_event("\"$name\" of the directory cannot sign in: an account created here has this name. See \"link\" in bin/user.php");
                return null;
            }
            $name = $known['username'];
        } else {
            // The name was given to somebody else since. Whoever had it keeps
            // their secrets, and nobody inherits them.
            db()->prepare('UPDATE users SET username = ? WHERE id = ?')
                ->execute([name_set_aside($name, (string) $other['id']), $other['id']]);
        }
    }
    if ($known === null) {
        db()->prepare(
            'INSERT INTO users (username, pass_hash, created, is_admin, source, external_id, verified)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $name, directory_stamp($person), time(), $person['admin'] ? 1 : 0, $person['source'], $person['id'], time(),
        ]);
        return account_of_person($person['id'], $person['source']);
    }
    $admin = company_names_admins($person['source']) ? (int) $person['admin'] : (int) $known['is_admin'];
    db()->prepare('UPDATE users SET username = ?, pass_hash = ?, is_admin = ?, verified = ?, left_at = NULL WHERE id = ?')
        ->execute([$name, directory_stamp($person), $admin, time(), $known['id']]);
    if ($admin === 0 && (int) $known['is_admin'] === 1) {
        withdraw_invitations_of((int) $known['id']);
    }
    return (int) $known['disabled'] === 1 ? null : account_of_person($person['id'], $person['source']);
}

// Short enough to remain a name, without cutting a character in two.
function name_set_aside(string $name, string $mark): string
{
    preg_match('/^.{0,160}/su', $name, $m);
    while (strlen($m[0]) > 160) {
        $m[0] = preg_replace('/.$/su', '', $m[0]);
    }
    return "$m[0]~$mark";
}

function account_of_person(string $id, string $source): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE source = ? AND external_id = ?');
    $stmt->execute([$source, $id]);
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

// The account as the company sees it now, or null when it is no longer welcome.
// Asked wherever a session or a token is used: neither ends by itself when
// somebody leaves.
//
// The company is asked again once its last answer is old enough. While it is out
// of reach that answer holds, but not for ever: $unknown is then true, for nobody said
// that they left.
function still_welcome(array $user, ?bool &$unknown = null): ?array
{
    $unknown = false;
    if ($user['source'] === 'local') {
        return $user;
    }
    $settings = source_settings($user['source']);
    if ($settings === null) {
        return null;
    }
    $age = time() - (int) $user['verified'];
    // An age below zero means the clock was set back: that answer proves nothing.
    if ($age >= 0 && $age < (int) $settings['recheck']) {
        return $user['left_at'] === null ? $user : null;
    }
    $trusted = $user['left_at'] === null && $age >= 0 && $age < (int) $settings['grace'] ? $user : null;
    try {
        $person = $user['source'] === 'ldap'
            ? ldap_person(reach('ldap', static fn () => ldap_reader($settings)), $settings, ldap_by_id($settings, $user['external_id']))
            : sso_again($user, $settings, $trusted === null);
    } catch (DirectoryUnavailable $e) {
        log_breakdown($user['source'], $e);
        // A mistake in the settings concerns everybody just as much.
        if (!$e instanceof RecordUnclear && !$e instanceof DirectoryResting) {
            milestone(breakdown($user['source']));
        }
        $unknown = $trusted === null && $user['left_at'] === null;
        return $trusted;
    } catch (AccessSuspended) {
        suspend_access((int) $user['id']);
        return null;
    }
    if ($person === false) {
        return $trusted;
    }
    if ($person === null || !$person['member']) {
        close_access((int) $user['id']);
        return null;
    }
    return directory_account($person);
}

// Ends all that was opened by an account the company no longer vouches for. It is not
// disabled: coming back to the company is enough to sign in again. Nor are its API tokens
// deleted: they open nothing meanwhile, and a mistake in a group would have every script
// of the company given a new one.
//
// $rights: whether it also loses those of an administrator.
function close_access(int $id, bool $rights = true): void
{
    $closed = atomically(static function () use ($id, $rights): bool {
        $first = db()->prepare('UPDATE users SET left_at = ? WHERE id = ? AND left_at IS NULL');
        $first->execute([time(), $id]);
        db()->prepare('UPDATE users SET verified = ?, session_epoch = session_epoch + 1' . ($rights ? ', is_admin = 0' : '') . ' WHERE id = ?')
            ->execute([time(), $id]);
        withdraw_invitations_of($id);
        return $first->rowCount() === 1;
    });
    if ($closed) {
        log_event('the company no longer vouches for "' . account_name($id) . '": its access is closed');
    }
}

// Somebody who can still get in when the directory does not answer.
function local_admin_exists(): bool
{
    return (int) db()->query(
        "SELECT COUNT(*) FROM users WHERE source = 'local' AND is_admin = 1 AND disabled = 0 AND pass_hash <> ''"
    )->fetchColumn() > 0;
}
