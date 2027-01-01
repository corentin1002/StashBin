<?php
// Who is signed in, what they may open, and the CSRF token of their forms.
declare(strict_types=1);

// How long "stay signed in" lasts, counted from signing in.
const REMEMBER_DAYS = 30;

// Otherwise, in seconds: how long a session lasts without a visit, and at most.
const SESSION_IDLE = 2 * 3600;
const SESSION_LONGEST = 24 * 3600;

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(session_cookie());
    // A new session would take the place, in the browser, of the one it did not send.
    if (field($_COOKIE, session_cookie()) === '' && posted_from_elsewhere()) {
        return;
    }
    session_set_cookie_params(cookie_options());
    // PHP refuses a malformed identifier without replacing it, and that browser would
    // be shut out until its cookies are cleared.
    if (preg_match('/^[A-Za-z0-9,-]{22,256}$/D', field($_COOKIE, session_cookie())) !== 1) {
        session_id((string) session_create_id());
    }
    // PHP cleans up after some twenty minutes, now and then: our own limits decide.
    ini_set('session.gc_maxlifetime', (string) SESSION_IDLE);
    if (!session_start()) {
        throw new RuntimeException('no session can be kept: check session.save_path in php.ini, and that there is room left.');
    }
    if (!empty($_SESSION['user_id'])) {
        $now = time();
        if ($now - ($_SESSION['seen'] ?? $now) > SESSION_IDLE || $now - ($_SESSION['since'] ??= $now) > SESSION_LONGEST) {
            $_SESSION = [];
        } else {
            $_SESSION['seen'] = $now;
        }
    }
    // Here rather than in current_user(): a form left open must find its CSRF
    // token again even when the session that issued it is gone.
    if (empty($_SESSION['user_id']) && auth_enabled()) {
        resume_login();
    }
}

// Over HTTPS, a browser only takes a cookie named like that from this very site: one
// next to it (other.example.com) could otherwise plant a session of its own here, and
// receive the secrets created in it.
function own_cookie(string $name): string
{
    return (request_is_https() ? '__Host-' : '') . $name;
}

function session_cookie(): string
{
    return own_cookie(config()['session_name']);
}

function cookie_options(): array
{
    return [
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => request_is_https(),
        'path' => '/',
    ];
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
    // Nothing of whoever was here before: a notice may hold their new API token.
    $_SESSION = [];
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['fingerprint'] = session_fingerprint($user);
    $_SESSION['since'] = $_SESSION['seen'] = time();
}

function remember_cookie(): string
{
    return own_cookie(config()['session_name'] . '_remember');
}

// Keeps this browser signed in once its session is gone. Only a digest of the token is stored, with
// the fingerprint a session carries: whatever ends the account's sessions ends
// this too.
function remember_login(array $user): void
{
    forget_login();
    $token = random_token(32);
    $expires = time() + REMEMBER_DAYS * 86400;
    db()->prepare('INSERT INTO remembered_logins (token_hash, user_id, fingerprint, expires) VALUES (?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $user['id'], session_fingerprint($user), $expires]);
    setcookie(remember_cookie(), $token, ['expires' => $expires] + cookie_options());
    $_SESSION['csrf'] = remembered_csrf($token);
}

// Withdraws what this browser was given, on the server as well: a copy of the
// cookie is worth nothing afterwards.
function forget_login(): void
{
    $token = field($_COOKIE, remember_cookie());
    if ($token === '') {
        return;
    }
    db()->prepare('DELETE FROM remembered_logins WHERE token_hash = ?')->execute([hash('sha256', $token)]);
    setcookie(remember_cookie(), '', ['expires' => 1] + cookie_options());
    unset($_COOKIE[remember_cookie()]);
}

function resume_login(): void
{
    $token = field($_COOKIE, remember_cookie());
    if ($token === '') {
        return;
    }
    $stmt = db()->prepare(
        'SELECT u.id, u.pass_hash, u.session_epoch, u.disabled, r.fingerprint
           FROM remembered_logins r JOIN users u ON u.id = r.user_id
          WHERE r.token_hash = ? AND r.expires > ?'
    );
    $stmt->execute([hash('sha256', $token), time()]);
    $user = $stmt->fetch();
    $stmt->closeCursor();
    if (!$user || (int) $user['disabled'] === 1 || !hash_equals(session_fingerprint($user), $user['fingerprint'])) {
        forget_login();
        return;
    }
    open_session($user);
    $_SESSION['csrf'] = remembered_csrf($token);
}

// The same for every session this token opens: a secret being written when one of
// them ends can still be sent.
function remembered_csrf(string $token): string
{
    return hash_hmac('sha256', 'csrf', $token);
}

// Changing a password has to put out whoever was using the old one: a session
// opened under it stops being recognised, on every machine at once.
function current_user(): ?array
{
    // Whoever was signed in when authentication was turned off is nobody any more.
    if (!auth_enabled()) {
        return null;
    }
    start_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT id, username, pass_hash, session_epoch, is_admin, disabled, source, external_id, verified, left_at
           FROM users WHERE id = ?'
    );
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();
    $stmt->closeCursor();
    $user = $user ? still_welcome($user) : null;
    if (!$user || (int) $user['disabled'] === 1
        || !hash_equals(session_fingerprint($user), (string) ($_SESSION['fingerprint'] ?? ''))) {
        return null;
    }
    if ((int) $user['is_admin'] === 1) {
        note_https();
    }
    return ['id' => $user['id'], 'username' => $user['username'], 'is_admin' => (int) $user['is_admin'] === 1,
        'source' => $user['source']];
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
        $_SESSION['wanted'] = basename((string) $_SERVER['SCRIPT_NAME'], '.php');
        header('Location: login.php' . lang_param());
        exit;
    }
    return $user;
}

// Where to go once signed in: the page that asked for it, if it is one to go back to.
// Asked before open_session(), which forgets everything.
function wanted_page(): string
{
    start_session();
    $wanted = $_SESSION['wanted'] ?? '';
    return in_array($wanted, ['secrets', 'account', 'tokens', 'admin', 'users', 'invitations'], true) ? $wanted : 'index';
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
// an account. $also is a second sentence: its key, then its variables.
function leave_notice(
    string $page,
    string $message,
    array $vars = [],
    bool $refused = false,
    ?string $token = null,
    array $query = [],
    array $also = []
): never {
    start_session();
    $_SESSION['notices'][$page] = compact('message', 'vars', 'refused', 'token', 'also');
    $query = http_build_query($query);
    header("Location: $page.php" . ($query === '' ? lang_param() : "?$query" . lang_param('&')));
    exit;
}

function take_notice(string $page): ?array
{
    start_session();
    $notice = $_SESSION['notices'][$page] ?? null;
    unset($_SESSION['notices'][$page]);
    return $notice;
}
