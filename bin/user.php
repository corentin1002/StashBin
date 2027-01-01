#!/usr/bin/env php
<?php
// Management of the users allowed to create secrets.
//
//   php bin/user.php add <user>      create an account (password prompted for)
//   php bin/user.php passwd <user>   change the password
//   php bin/user.php del <user>      delete the account; when some of its secrets can
//                                    still be read, say what becomes of them:
//                                    --keep-secrets or --delete-secrets
//   php bin/user.php promote <user>  make it an administrator
//   php bin/user.php demote <user>   make it an ordinary account again
//   php bin/user.php disable <user>  close it without deleting it
//   php bin/user.php enable <user>   open it again
//   php bin/user.php link <user> [name]   hand the account over to the person of
//                                    that name in the company's directory, or to
//                                    whoever opened the account of that name
//   php bin/user.php unlink <user>   take it back, with a password of its own
//   php bin/user.php list            list the accounts
//   php bin/user.php space           what the secrets of each one take up
//
// The way back in when nobody can administer the instance any more: nothing
// here is refused for being done to the last administrator.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';
refuse_root();

function prompt_password(string $label): string
{
    fwrite(STDOUT, $label . ': ');
    // Hosts that disable the function show the password as it is typed.
    $echo = static fn (string $mode) => function_exists('shell_exec') && shell_exec("stty $mode 2>/dev/null");
    $echo('-echo');
    // A list written on Windows ends its lines with two characters.
    $password = rtrim((string) fgets(STDIN), "\r\n");
    $again = $password;
    if (stream_isatty(STDIN)) {
        // Typed without seeing it: a slip would lock the person out.
        fwrite(STDOUT, "\nOnce more: ");
        $again = rtrim((string) fgets(STDIN), "\r\n");
    }
    $echo('echo');
    fwrite(STDOUT, "\n");
    if ($again !== $password) {
        fwrite(STDERR, "These are two different passwords. Nothing was done.\n");
        exit(1);
    }
    $problem = password_problem($password);
    if ($problem !== null) {
        fwrite(STDERR, $problem === 'password_short'
            ? "The password must be at least 8 characters long.\n"
            : "The password must be at most 72 bytes long.\n");
        exit(1);
    }
    return $password;
}

function known_account_id(string $username): ?int
{
    $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $id = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $id === false ? null : (int) $id;
}

function account_id(string $username): int
{
    $id = known_account_id($username);
    if ($id === null) {
        fwrite(STDERR, "User \"$username\" not found.\n");
        exit(1);
    }
    return $id;
}

// What this account leaves behind is settled before it goes: nobody could delete
// those secrets afterwards.
function delete_or_ask(int $id, string $username, ?string $choice): void
{
    $left = readable_secrets($id)[$id] ?? null;
    if ($left !== null && $choice === null) {
        fwrite(STDERR, "\"$username\" has {$left['live']} secret(s) that can still be read, {$left['endless']} of them for ever,\n"
            . "and nobody could delete them once the account is gone. Add --delete-secrets or\n--keep-secrets to say what becomes of them.\n");
        exit(1);
    }
    change_account($id, $choice === '--delete-secrets' ? 'delete-all' : 'delete');
}

$command = $argv[1] ?? 'help';
$username = trim($argv[2] ?? '');

// "add boss --admin" used to create an ordinary account without a word.
$extra = array_slice($argv, 3);
$understood = match ($command) {
    'del'  => $extra === [] || in_array($extra, [['--keep-secrets'], ['--delete-secrets']], true),
    'link' => count($extra) <= 1,
    default => $extra === [] && !str_starts_with($username, '-'),
};
if (!$understood) {
    fwrite(STDERR, 'Not understood: ' . implode(' ', $extra ?: [$username]) . ". Nothing was done; see \"help\".\n"
        . ($command === 'add' ? "An account is made an administrator with \"promote\".\n" : ''));
    exit(1);
}

if (!isset($argv[2]) && in_array($command, ['add', 'passwd', 'del', 'promote', 'demote', 'disable', 'enable', 'link', 'unlink'], true)) {
    fwrite(STDERR, "Usage: php bin/user.php $command <user>\n");
    exit(1);
}

// Accounts stay manageable on an open instance, but serve no purpose there:
// saying so saves wondering why no sign-in is ever asked for.
if (!auth_enabled() && in_array($command, ['add', 'passwd', 'del', 'promote', 'demote', 'disable', 'enable', 'link', 'unlink', 'list'], true)) {
    fwrite(STDERR, "Note: authentication is disabled (the \"auth\" setting); accounts are not used.\n");
}

switch ($command) {
    case 'add':
        if (!valid_username($username)) {
            fwrite(STDERR, "This name is empty, too long, or contains a colon, or characters that cannot be seen.\n");
            exit(1);
        }
        $password = prompt_password("Password for \"$username\"");
        $id = create_account($username, password_hash($password, PASSWORD_DEFAULT));
        if ($id === null) {
            fwrite(STDERR, 'User "' . (known_username($username) ?? $username) . "\" already exists.\n");
            exit(1);
        }
        echo "User \"$username\" created.\n";
        break;

    case 'passwd':
        $id = account_id($username);
        if (!is_local_account($id)) {
            fwrite(STDERR, "\"$username\" does not sign in with a password of ours. See \"unlink\".\n");
            exit(1);
        }
        set_password($id, prompt_password("New password for \"$username\""));
        echo "Password for \"$username\" updated.\n";
        break;

    case 'del':
    case 'promote':
    case 'demote':
    case 'disable':
    case 'enable':
        $id = account_id($username);
        if (in_array($command, ['promote', 'demote'], true) && company_names_admins(account_source($id))) {
            fwrite(STDERR, "The administrators among these accounts are the members of \"admin_group\": change it there.\n");
            exit(1);
        }
        $waiting = $command === 'promote' || $command === 'enable' ? [] : invited_by($id);
        if ($command === 'del') {
            delete_or_ask($id, $username, $extra[0] ?? null);
        } else {
            change_account($id, $command);
        }
        $done = [
            'del'     => 'is deleted',
            'promote' => 'is now an administrator',
            'demote'  => 'is no longer an administrator',
            'disable' => 'is disabled, and its API tokens, if any, are deleted',
            'enable'  => 'is enabled',
        ][$command];
        echo "User \"$username\" $done.\n";
        if ($waiting !== []) {
            echo 'The links it issued no longer work: ' . implode(', ', $waiting) . ".\n";
        }
        break;

    case 'link':
        $id = account_id($username);
        $other = trim($argv[3] ?? '');
        $theirs = $other === '' ? null : known_account_id($other);
        if ($theirs !== null && !is_local_account($theirs)) {
            $problem = merge_account($id, $theirs);
            if ($problem === null) {
                echo "\"$username\" now belongs to whoever opened \"$other\", with the secrets of both.\n";
                break;
            }
        } elseif (ldap_settings(config()) === null && sso_settings(config()) !== null) {
            $problem = "Have this person sign in once, and give the name of the account it opened: link $username $username~…";
        } else {
            $problem = link_account($id, $other === '' ? $username : $other);
        }
        if ($problem !== null) {
            fwrite(STDERR, "$problem\n");
            exit(1);
        }
        echo "\"$username\" now signs in with the password of the directory, as \"" . account_name($id) . "\".\n";
        if ((ldap_settings(config())['group'] ?? '') !== '') {
            echo "They have to be in the group of the \"ldap\" setting, as anybody.\n";
        }
        break;

    case 'unlink':
        $id = account_id($username);
        if (is_local_account($id)) {
            fwrite(STDERR, "\"$username\" already signs in with a password of ours. See \"passwd\".\n");
            exit(1);
        }
        unlink_account($id, prompt_password("Password for \"$username\""));
        echo "\"$username\" now signs in with this password.\n";
        break;

    case 'list':
        foreach (db()->query('SELECT username, created, is_admin, disabled, source, left_at FROM users ORDER BY username') as $row) {
            printf(
                "%-24s created on %s%s%s%s%s\n",
                $row['username'],
                date('Y-m-d', (int) $row['created']),
                (int) $row['is_admin'] === 1 ? ', administrator' : '',
                (int) $row['disabled'] === 1 ? ', disabled' : '',
                ['ldap' => ', from the directory', 'sso' => ', from single sign-on'][$row['source']] ?? '',
                $row['left_at'] === null ? '' : ', access closed on ' . date('Y-m-d', (int) $row['left_at'])
            );
        }
        break;

    case 'space':
        foreach (space_by_account() as $row) {
            printf("%-24s %10s  %d secret(s)\n", $row['username'] ?? '(deleted accounts)', human_bytes($row['bytes']), $row['secrets']);
        }
        break;

    default:
        fwrite($command === 'help' ? STDOUT : STDERR, "Usage: php bin/user.php {add|passwd|del|promote|demote|disable|enable|link|unlink|list|space} [user]\n");
        exit($command === 'help' ? 0 : 1);
}
