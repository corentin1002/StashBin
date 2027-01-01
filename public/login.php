<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();

// Without authentication there is nothing to sign in to: no form, and not even
// a session opened in passing.
if (!auth_enabled()) {
    header('Location: index.php' . lang_param());
    exit;
}

start_session();

if (current_user() !== null) {
    header('Location: index.php' . lang_param());
    exit;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        $error = t(field($_COOKIE, session_cookie()) === '' ? 'login.no_cookie' : 'login.expired');
    } else {
        // Counted rather than slowed down: a sleep() holds a PHP process for
        // its whole duration, and a handful of failures sent together was
        // enough to leave none for anybody else.
        try {
            $user = sign_in(field($_POST, 'username'), field($_POST, 'password'));
        } catch (DirectoryUnavailable $e) {
            log_breakdown('ldap', $e);
            http_response_code(503);
            $error = t('login.directory_down');
            $user = null;
        }
        if (is_array($user)) {
            // Whoever this browser was kept signed in as is not who signs in now.
            $next = wanted_page();
            forget_login();
            open_session($user);
            if (field($_POST, 'remember') === '1') {
                remember_login($user);
            }
            header("Location: $next.php" . lang_param());
            exit;
        }
        if (is_int($user)) {
            http_response_code(429);
            $error = t('login.throttled', ['minutes' => (int) ceil($user / 60)]);
        } elseif ($error === null) {
            $error = t('login.bad_credentials') . (directory_enabled() ? ' ' . t('login.bad_credentials_company') : '');
        }
    }
}

// A form nobody can get through would not say why. Nothing is given away: an
// account can only be created from the server itself.
$empty = !directory_enabled() && sso_settings(config()) === null && count_accounts() === 0;
?>
<?= page_start('login.page_title', width: 'narrow') ?>
  <div>
    <h1><?= e(t('login.heading')) ?></h1>
    <p class="muted"><?= e(t('login.intro')) ?></p>
  </div>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
<?= notice_line(take_notice('login')) ?>
  <?php if ($empty): ?>
  <section class="card stack" id="first-account">
    <p><strong><?= e(t('login.empty_heading')) ?></strong></p>
    <p><?= e(t('login.empty_how')) ?></p>
    <pre>php bin/user.php add <?= e(t('login.empty_name')) ?></pre>
    <p><?= e(t('login.empty_then')) ?></p>
  </section>
  <?php else: ?>
  <?php $sso = sso_settings(config()); ?>
  <?php if ($sso !== null): ?>
  <a class="btn wide" id="sso" href="sso.php<?= e(lang_param()) ?>"><?= e(t('sso.button', ['label' => $sso['label']])) ?></a>
  <p class="muted"><a id="sso-remember" href="sso.php?remember=1<?= e(lang_param('&')) ?>"><?= e(t('sso.remember')) ?></a><br><?= e(t('login.remember_help', ['days' => REMEMBER_DAYS])) ?></p>
  <p class="muted"><?= e(t(directory_enabled() ? 'sso.or_directory' : 'sso.or')) ?></p>
  <?php elseif (directory_enabled()): ?>
  <p class="muted" id="which-password"><?= e(t('login.company')) ?></p>
  <?php endif; ?>
  <?php $name = trim(field($_POST, 'username')); ?>
  <form method="post" action="login.php<?= e(lang_param()) ?>" class="card stack">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label><?= e(t('login.username')) ?>
      <input type="text" name="username" value="<?= e($name) ?>" required <?= $name === '' && $sso === null ? 'autofocus' : '' ?> autocomplete="username" autocapitalize="none" spellcheck="false">
    </label>
    <label><?= e(t('login.password')) ?>
      <input type="password" name="password" required <?= $name === '' ? '' : 'autofocus' ?> autocomplete="current-password">
    </label>
    <label class="checkbox">
      <input type="checkbox" name="remember" value="1">
      <span><?= e(t('login.remember')) ?>
        <span class="muted"><?= e(t('login.remember_help', ['days' => REMEMBER_DAYS])) ?></span></span>
    </label>
    <button type="submit"<?= $sso === null ? '' : ' class="quiet"' ?>><?= e(t('login.submit')) ?></button>
  </form>
  <?php if (!directory_enabled()): ?>
  <p class="muted"><?= e(t('login.forgotten')) ?></p>
  <?php endif; ?>
  <?php endif; ?>
<?= page_end('common') ?>
