<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
vary_language();
require_login();

// Before any output: see index.php.
$csrf = csrf_token();

// Opening the link only shows a button. A chat application fetching it for a
// preview must not delete anything, and a GET is all it ever sends.
$id = field($_GET, 'id');
$outcome = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = field($_POST, 'id');
    $outcome = check_csrf(field($_POST, 'csrf'))
        ? delete_by_token($id, field($_POST, 'token'))
        : 'bad_csrf';
    http_response_code(['deleted' => 200, 'not_found' => 404][$outcome] ?? 403);
}
?>
<!doctype html>
<html lang="<?= e(locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(t('delete.page_title')) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<body data-i18n="<?= e(client_strings()) ?>">
<main>
  <header><h1>🔐 StashBin</h1></header>

  <?php if ($outcome !== null): ?>
  <p class="<?= $outcome === 'deleted' ? 'warn' : 'error' ?>" id="delete-outcome"><?= e(t('delete.' . $outcome)) ?></p>
  <?php else: ?>
  <p class="warn"><?= e(t('delete.warning')) ?></p>
  <h2 class="ident"><?= e($id) ?></h2>
  <!-- The token sits after the "#", which browsers do not send: it reaches the
       server when the button is pressed, and never its access log. Only a
       script can read it there, hence the button it has to enable. -->
  <noscript>
    <p class="warn"><?= e(t('delete.noscript')) ?></p>
  </noscript>
  <form id="delete-form" method="post" action="delete.php<?= e(lang_param()) ?>">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="id" value="<?= e($id) ?>">
    <input type="hidden" name="token" id="delete-token">
    <button type="submit" id="delete-btn" disabled><?= e(t('delete.confirm')) ?></button>
    <p class="error hidden" id="delete-error"></p>
  </form>
  <?php endif; ?>
</main>
<script src="assets/stashbin.js"></script>
</body>
</html>
