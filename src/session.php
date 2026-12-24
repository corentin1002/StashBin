<?php
// Who is signed in, what they may open, and the CSRF token of their forms.
declare(strict_types=1);

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(config()['session_name']);
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => request_is_https(),
        'path' => '/',
    ]);
    session_start();
}

// What ties a session to the password that opened it, and to a number that goes
// up when an account is closed: opening it again must not bring back sessions it
// was closed to stop. A digest rather than the stored hash itself, which has no
// business in a session file.
function session_fingerprint(array $user): string
{
    return hash('sha256', $user['session_epoch'] . ':' . $user['pass_hash']);
}

// Turns the current session into one that belongs to this account. A new
// identifier and a new CSRF token, so that what was planted before signing in is
// worth nothing after.
function open_session(array $user): void
{
    start_session();
    session_regenerate_id(true);
    unset($_SESSION['csrf']);
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['fingerprint'] = session_fingerprint($user);
}

// Changing a password has to put out whoever was using the old one: a session
// opened under it stops being recognised, on every machine at once.
function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $stmt = db()->prepare('SELECT id, username, pass_hash, session_epoch, is_admin, disabled FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    $stmt->closeCursor();
    if (!$user || (int) $user['disabled'] === 1
        || !hash_equals(session_fingerprint($user), (string) ($_SESSION['fingerprint'] ?? ''))) {
        return null;
    }
    return ['id' => $user['id'], 'username' => $user['username'], 'is_admin' => (int) $user['is_admin'] === 1];
}

// The right to create and delete a secret. With authentication disabled there
// are no accounts at all: every visitor is authorised.
function is_authorized(): bool
{
    return !auth_enabled() || current_user() !== null;
}

// Returns null when authentication is disabled: there is then no user to name,
// and the caller must cope with that rather than invent one.
function require_login(): ?array
{
    if (!auth_enabled()) {
        return null;
    }
    $user = current_user();
    if ($user === null) {
        header('Location: login.php' . lang_param());
        exit;
    }
    return $user;
}

// The administration pages. Without accounts there is nobody to be one: an open
// instance has no administration, rather than one open to everybody.
function require_admin(): array
{
    $user = require_login();
    if ($user === null || !$user['is_admin']) {
        header('Location: index.php' . lang_param());
        exit;
    }
    return $user;
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(string $token): bool
{
    start_session();
    return !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

// Sends the browser back to a page with a word to show there, once. The token
// of an invitation goes the same way rather than through the address: it opens
// an account.
function leave_notice(
    string $page,
    string $message,
    array $vars = [],
    bool $refused = false,
    ?string $token = null
): never {
    start_session();
    $_SESSION['notices'][$page] = compact('message', 'vars', 'refused', 'token');
    header("Location: $page.php" . lang_param());
    exit;
}

function take_notice(string $page): ?array
{
    start_session();
    $notice = $_SESSION['notices'][$page] ?? null;
    unset($_SESSION['notices'][$page]);
    return $notice;
}
