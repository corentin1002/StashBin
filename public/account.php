<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
$user = require_login();

// Without accounts there is no password to change.
if ($user === null) {
    header('Location: index.php' . lang_param());
    exit;
}

$outcome = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new = field($_POST, 'new');
    if (!check_csrf(field($_POST, 'csrf'))) {
        $outcome = 'expired';
    } elseif ($new !== field($_POST, 'again')) {
        $outcome = 'password_mismatch';
    } else {
        $outcome = password_problem($new);
    }
    // The current password is asked for again, and counted like a sign-in: a
    // session left open must not be enough to take the account over, nor a
    // place to guess at leisure.
    if ($outcome === null) {
        $attempt = claim_login_attempt($user['username'], client_ip());
        if ($attempt === null) {
            http_response_code(429);
            header('Retry-After: ' . login_window());
            $outcome = 'throttled';
        } elseif (($account = verify_credentials($user['username'], field($_POST, 'current'))) === null) {
            $outcome = 'password_wrong';
        } else {
            release_login_attempt($attempt);
            // Every other session of this account closes; this one is opened
            // again under the new password.
            $account = ['pass_hash' => set_password((int) $user['id'], $new)] + $account;
            open_session($account);
            if (field($_COOKIE, remember_cookie()) !== '') {
                remember_login($account);
            }
            header('Location: account.php?done=changed' . lang_param('&'));
            exit;
        }
    }
}
$minutes = ['minutes' => (int) ceil(login_window() / 60)];
$csrf = csrf_token();
?>
<?= page_start('account.page_title', $user, 'account', 'narrow') ?>
  <div>
    <h1><?= e(t('account.heading')) ?></h1>
    <p class="muted"><?= e($user['username']) ?></p>
  </div>

  <?php if ($outcome !== null): ?>
  <p class="error" id="outcome" role="alert"><?= e(t('account.' . $outcome, $minutes)) ?></p>
  <?php elseif (field($_GET, 'done') === 'changed'): ?>
  <p class="ok" id="outcome" role="status"><?= e(t('account.changed')) ?></p>
  <?php endif; ?>

  <form method="post" action="account.php<?= e(lang_param()) ?>" class="card stack">
    <h2><?= e(t('account.change_heading')) ?></h2>
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <!-- For password managers, which file a password under a name. -->
    <input type="text" name="username" value="<?= e($user['username']) ?>" autocomplete="username" hidden readonly>
    <label><?= e(t('account.current')) ?>
      <input type="password" name="current" required autocomplete="current-password">
    </label>
    <label><?= e(t('account.new')) ?>
      <input type="password" name="new" required minlength="8" autocomplete="new-password">
    </label>
    <label><?= e(t('account.again')) ?>
      <input type="password" name="again" required minlength="8" autocomplete="new-password">
    </label>
    <button type="submit"><?= e(t('account.submit')) ?></button>
  </form>
<?= page_end('common') ?>
