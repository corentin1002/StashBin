<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
start_session();

// Only the button signs anyone out. As a plain link, any page on the web could
// do it to a visitor by pointing there.
$asked = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($asked && check_csrf(field($_POST, 'csrf'))) {
    forget_login();
    $_SESSION = [];
    session_destroy();
    $asked = false;
}

$user = $asked ? current_user() : null;
if ($user === null) {
    // The creation page sends whoever has no session on to sign in.
    header('Location: index.php' . lang_param());
    exit;
}
// The button of a page opened before signing in again. Whoever pressed it may be
// about to walk away.
http_response_code(403);
?>
<?= page_start('logout.page_title', $user, width: 'narrow') ?>
  <h1><?= e(t('logout.heading')) ?></h1>
  <p class="warn" role="alert"><?= e(t('logout.still', ['user' => $user['username']])) ?></p>
  <form method="post" action="logout.php<?= e(lang_param()) ?>">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <button type="submit" autofocus><?= e(t('nav.logout')) ?></button>
  </form>
<?= page_end('common') ?>
