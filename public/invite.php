<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();

if (!auth_enabled()) {
    header('Location: index.php' . lang_param());
    exit;
}

// Before any output: see index.php.
$csrf = csrf_token();

$outcome = null;
$username = '';
if (field($_GET, 'check') !== '') {
    // Asked by the page itself as it opens, and spends nothing: nobody should choose
    // a password before being told that the link is no good.
    $found = $_SERVER['REQUEST_METHOD'] === 'POST' && check_csrf(field($_POST, 'csrf')) ? find_invitation(field($_POST, 'token')) : null;
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($found === null
        ? ['refused' => t('account.bad_invitation')]
        : ['username' => $found['username'], 'says' => t('invite.account', ['user' => $found['username']])], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        $outcome = 'expired';
    } elseif (field($_POST, 'new') !== field($_POST, 'again')) {
        $outcome = 'password_mismatch';
    } else {
        // Read before the link is spent: nothing else tells them their name.
        $username = find_invitation(field($_POST, 'token'))['username'] ?? '';
        $outcome = accept_invitation(field($_POST, 'token'), field($_POST, 'new'));
    }
    if ($outcome !== 'accepted') {
        http_response_code($outcome === 'bad_invitation' || $outcome === 'expired' ? 403 : 400);
    }
}
// A password that will not do, or a page left open too long, is worth another
// try; a spent link is not. The
// token comes back with the form: this address no longer carries it.
$retry = in_array($outcome, ['expired', 'password_mismatch', 'password_short', 'password_long'], true);
$token = $retry ? field($_POST, 'token') : '';
?>
<?= page_start('invite.page_title', width: 'narrow', languages: $outcome === null) ?>
  <h1><?= e(t('invite.heading')) ?></h1>
  <?php if ($outcome !== null): ?>
  <p class="<?= $outcome === 'accepted' ? 'ok' : 'error' ?>" id="outcome" role="status"><?= e(t('account.' . $outcome, ['user' => $username])) ?></p>
  <?php endif; ?>

  <?php if ($outcome === 'accepted'): ?>
  <p><a class="btn" href="login.php<?= e(lang_param()) ?>"><?= e(t('login.submit')) ?></a></p>
  <?php elseif ($outcome === null || $retry): ?>
  <p class="muted"><?= e(t('invite.intro')) ?></p>
  <!-- The token sits after the "#", for the same reason as in delete.php. -->
  <?php if (!$retry): ?>
  <?= unfinished_notice() ?>
  <noscript>
    <p class="warn"><?= e(t('invite.noscript')) ?></p>
  </noscript>
  <?php endif; ?>
  <form method="post" action="invite.php<?= e(lang_param()) ?>"<?= $retry ? '' : ' data-hash-token="missing_invitation" data-check="invite.php' . e(lang_param() === '' ? '?check=1' : lang_param() . '&check=1') . '"' ?> class="card stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <p class="error hidden" data-hash-error role="alert"></p>
    <p class="hidden" id="invited" role="status"></p>
    <!-- For the browser, which offers to remember the password under this name. -->
    <input type="text" name="username" value="<?= e($retry ? find_invitation($token)['username'] ?? '' : '') ?>" autocomplete="username" readonly hidden>
    <label><?= e(t('account.new')) ?>
      <input type="password" name="new" required minlength="8" autocomplete="new-password">
    </label>
    <label><?= e(t('account.again')) ?>
      <input type="password" name="again" required minlength="8" autocomplete="new-password">
    </label>
    <button type="submit" <?= $retry ? '' : 'disabled' ?>><?= e(t('invite.submit')) ?></button>
  </form>
  <?php endif; ?>
<?= page_end('token-form') ?>
