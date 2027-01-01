<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
// The address keeps its token through signing in only if it is opened again.
if (!is_authorized()) {
    leave_notice('login', 'delete.sign_in_first', refused: true);
}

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
// A page left open too long is worth another try. The token comes back with the
// form: this address no longer carries it.
$retry = $outcome === 'bad_csrf';
?>
<?= page_start('delete.page_title', current_user(), width: 'reading', languages: $outcome === null) ?>
  <h1><?= e(t('delete.heading')) ?></h1>

  <?php if ($outcome !== null): ?>
  <p class="<?= $outcome === 'deleted' ? 'ok' : 'error' ?>" id="delete-outcome" role="status"><?= e(t('delete.' . $outcome)) ?></p>
  <?php endif; ?>
  <?php if ($outcome === null || $retry): ?>
  <p class="warn"><?= e(t('delete.warning')) ?></p>
  <pre translate="no"><?= e($id) ?></pre>
  <!-- The token sits after the "#", which browsers do not send: it reaches the
       server when the button is pressed, and never its access log. Only a
       script can read it there, hence the button it has to enable. -->
  <?php if (!$retry): ?>
  <noscript>
    <p class="warn"><?= e(t(auth_enabled() ? 'delete.noscript' : 'delete.noscript_open')) ?></p>
  </noscript>
  <?php endif; ?>
  <?= $retry ? '' : unfinished_notice() ?>
  <form id="delete-form" method="post" action="delete.php<?= e(lang_param()) ?>"<?= $retry ? '' : ' data-hash-token="missing_token"' ?> class="stack">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="id" value="<?= e($id) ?>">
    <input type="hidden" name="token" value="<?= $retry ? e(field($_POST, 'token')) : '' ?>">
    <p class="error hidden" id="delete-error" data-hash-error role="alert"></p>
    <div class="actions">
      <button type="submit" id="delete-btn" class="danger wide"<?= $retry ? '' : ' disabled' ?>><?= e(t('delete.confirm')) ?></button>
    </div>
  </form>
  <?php endif; ?>
<?= page_end('token-form') ?>
