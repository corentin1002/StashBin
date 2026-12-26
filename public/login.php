<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();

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
        $error = t('login.expired');
    } else {
        $username = trim(field($_POST, 'username'));
        // Counted rather than slowed down: a sleep() holds a PHP process for
        // its whole duration, and a handful of failures sent together was
        // enough to leave none for anybody else.
        $attempt = claim_login_attempt($username, client_ip());
        if ($attempt === null) {
            http_response_code(429);
            header('Retry-After: ' . login_window());
            $error = t('login.throttled', ['minutes' => (int) ceil(login_window() / 60)]);
        } else {
            $user = verify_credentials($username, field($_POST, 'password'));
            if ($user !== null) {
                release_login_attempt($attempt);
                open_session($user);
                if (field($_POST, 'remember') === '1') {
                    remember_login($user);
                }
                note_login((int) $user['id']);
                header('Location: index.php' . lang_param());
                exit;
            }
            $error = t('login.bad_credentials');
        }
    }
}

// A form nobody can get through would not say why. Nothing is given away: an
// account can only be created from the server itself.
$empty = count_accounts() === 0;
?>
<?= page_start('login.page_title', width: 'narrow') ?>
  <div>
    <h1><?= e(t('login.heading')) ?></h1>
    <p class="muted"><?= e(t('login.intro')) ?></p>
  </div>
  <?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if ($empty): ?>
  <section class="card stack" id="first-account">
    <p><strong><?= e(t('login.empty_heading')) ?></strong></p>
    <p><?= e(t('login.empty_how')) ?></p>
    <pre>php bin/user.php add <?= e(t('login.empty_name')) ?></pre>
    <p><?= e(t('login.empty_then')) ?></p>
  </section>
  <?php else: ?>
  <form method="post" action="login.php<?= e(lang_param()) ?>" class="card stack">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <label><?= e(t('login.username')) ?>
      <input type="text" name="username" required autofocus autocomplete="username">
    </label>
    <label><?= e(t('login.password')) ?>
      <input type="password" name="password" required autocomplete="current-password">
    </label>
    <label class="checkbox">
      <input type="checkbox" name="remember" value="1">
      <span><?= e(t('login.remember')) ?>
        <span class="muted"><?= e(t('login.remember_help', ['days' => REMEMBER_DAYS])) ?></span></span>
    </label>
    <button type="submit"><?= e(t('login.submit')) ?></button>
  </form>
  <?php endif; ?>
<?= page_end() ?>
