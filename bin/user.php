#!/usr/bin/env php
<?php
// Management of the users allowed to create secrets.
//
//   php bin/user.php add <user>      create an account (password prompted for)
//   php bin/user.php passwd <user>   change the password
//   php bin/user.php del <user>      delete the account
//   php bin/user.php promote <user>  make it an administrator
//   php bin/user.php demote <user>   make it an ordinary account again
//   php bin/user.php disable <user>  close it without deleting it
//   php bin/user.php enable <user>   open it again
//   php bin/user.php list            list the accounts
//
// The way back in when nobody can administer the instance any more: nothing
// here is refused for being done to the last administrator.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

function prompt_password(string $label): string
{
    fwrite(STDOUT, $label . ': ');
    shell_exec('stty -echo 2>/dev/null');
    $password = rtrim((string) fgets(STDIN), "\n");
    shell_exec('stty echo 2>/dev/null');
    fwrite(STDOUT, "\n");
    $problem = password_problem($password);
    if ($problem !== null) {
        fwrite(STDERR, $problem === 'password_short'
            ? "The password must be at least 8 characters long.\n"
            : "The password must be at most 72 bytes long.\n");
        exit(1);
    }
    return $password;
}

function account_id(string $username): int
{
    $stmt = db()->prepare('SELECT id FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $id = $stmt->fetchColumn();
    $stmt->closeCursor();
    if ($id === false) {
        fwrite(STDERR, "User \"$username\" not found.\n");
        exit(1);
    }
    return (int) $id;
}

$command = $argv[1] ?? 'help';
$username = $argv[2] ?? null;

// Accounts stay manageable on an open instance, but serve no purpose there:
// saying so saves wondering why no sign-in is ever asked for.
if (!auth_enabled() && in_array($command, ['add', 'passwd', 'del', 'promote', 'demote', 'disable', 'enable', 'list'], true)) {
    fwrite(STDERR, "Note: authentication is disabled (the \"auth\" setting); accounts are not used.\n");
}

switch ($command) {
    case 'add':
        if (!$username) {
            fwrite(STDERR, "Usage: php bin/user.php add <user>\n");
            exit(1);
        }
        $username = trim($username);
        if (!valid_username($username)) {
            fwrite(STDERR, "This name is empty, too long, or contains control characters.\n");
            exit(1);
        }
        $password = prompt_password("Password for \"$username\"");
        try {
            $id = create_account($username, password_hash($password, PASSWORD_DEFAULT));
        } catch (PDOException $e) {
            fwrite(STDERR, "The account could not be created: {$e->getMessage()}\n");
            exit(1);
        }
        if ($id === null) {
            fwrite(STDERR, "User \"$username\" already exists.\n");
            exit(1);
        }
        echo "User \"$username\" created.\n";
        break;

    case 'passwd':
        if (!$username) {
            fwrite(STDERR, "Usage: php bin/user.php passwd <user>\n");
            exit(1);
        }
        $id = account_id($username);
        set_password($id, prompt_password("New password for \"$username\""));
        echo "Password for \"$username\" updated.\n";
        break;

    case 'del':
        if (!$username) {
            fwrite(STDERR, "Usage: php bin/user.php del <user>\n");
            exit(1);
        }
        change_account(account_id($username), 'delete');
        echo "User \"$username\" deleted.\n";
        break;

    case 'promote':
    case 'demote':
    case 'disable':
    case 'enable':
        if (!$username) {
            fwrite(STDERR, "Usage: php bin/user.php $command <user>\n");
            exit(1);
        }
        change_account(account_id($username), $command);
        $done = [
            'promote' => 'is now an administrator',
            'demote'  => 'is no longer an administrator',
            'disable' => 'is disabled',
            'enable'  => 'is enabled',
        ][$command];
        echo "User \"$username\" $done.\n";
        break;

    case 'list':
        foreach (db()->query('SELECT username, created, is_admin, disabled FROM users ORDER BY username') as $row) {
            printf(
                "%-24s created on %s%s%s\n",
                $row['username'],
                date('Y-m-d', (int) $row['created']),
                (int) $row['is_admin'] === 1 ? ', administrator' : '',
                (int) $row['disabled'] === 1 ? ', disabled' : ''
            );
        }
        break;

    default:
        fwrite($command === 'help' ? STDOUT : STDERR, "Usage: php bin/user.php {add|passwd|del|promote|demote|disable|enable|list} [user]\n");
        exit($command === 'help' ? 0 : 1);
}
