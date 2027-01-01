<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
$user = require_login();

// Without accounts, the API asks for nothing a token could replace.
if ($user === null) {
    header('Location: index.php' . lang_param());
    exit;
}
$self = (int) $user['id'];
$open = api_open(config());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        leave_notice('tokens', 'users.expired', refused: true);
    }
    $action = field($_POST, 'action');
    if ($action === 'create' && $open) {
        $name = trim(field($_POST, 'name'));
        if (!valid_token_name($name)) {
            leave_notice('tokens', 'tokens.bad_name', refused: true);
        }
        $expires = token_expiry(field($_POST, 'expires'), time());
        if ($expires === false) {
            leave_notice('tokens', 'tokens.bad_expiry', refused: true);
        }
        leave_notice('tokens', 'tokens.created', ['name' => $name], token: create_token($self, $name, $expires));
    }
    if ($action === 'revoke' && revoke_token($self, (int) field($_POST, 'id'))) {
        leave_notice('tokens', 'tokens.revoked');
    }
    leave_notice('tokens', 'users.nothing_done', refused: true);
}

$notice = take_notice('tokens');
$new = $notice['token'] ?? null;
$tokens = list_tokens($self);
$csrf = csrf_token();
?>
<?= page_start('tokens.page_title', $user, 'tokens', 'reading', languages: $new === null) ?>
  <div>
    <h1><?= e(t('tokens.heading')) ?></h1>
    <p class="muted"><?= t_html('tokens.intro', [
        '{docs}' => '<a href="' . e(documentation_url('API')) . '" target="_blank" rel="noopener">' . e(t('tokens.docs')) . '</a>',
    ]) ?></p>
  </div>
<?= notice_line($notice) ?>

  <?php if ($new !== null): ?>
  <section id="new-token" class="card">
    <label for="token"><?= e(t('tokens.new', $notice['vars'])) ?></label>
    <div class="copy-row">
      <input type="text" id="token" readonly value="<?= e($new) ?>">
      <button type="button" class="copy" data-copy="token"><?= e(t('create.copy')) ?></button>
    </div>
    <p class="muted"><?= e(t('tokens.once')) ?></p>
  </section>
  <?php endif; ?>

  <?php if (!$open): ?>
  <p class="card" id="api-closed"><?= e(t('tokens.closed')) ?></p>
  <?php else: ?>
  <form method="post" action="tokens.php<?= e(lang_param()) ?>" id="create-token" class="card stack">
    <h2><?= e(t('tokens.create_heading')) ?></h2>
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label><?= e(t('tokens.name')) ?>
      <input type="text" name="name" required maxlength="100" autocomplete="off">
    </label>
    <label><?= e(t('tokens.expires')) ?>
      <input type="date" name="expires" min="<?= gmdate('Y-m-d') ?>">
    </label>
    <div class="actions">
      <button type="submit" name="action" value="create" class="wide<?= $new === null ? '' : ' quiet' ?>"><?= e(t('tokens.create')) ?></button>
    </div>
  </form>
  <?php endif; ?>

  <section class="stack">
    <h2><?= e(t('tokens.list_heading')) ?></h2>
    <?php if ($tokens === []): ?>
    <p class="card muted" id="no-token"><?= e(t('tokens.empty')) ?></p>
    <?php else: ?>
    <div class="list">
    <?php foreach ($tokens as $token): ?>
    <article class="line token<?= $token['expired'] ? ' gone' : '' ?>" aria-label="<?= e($token['name']) ?>">
      <div class="what">
        <span class="ident"><?= e($token['name']) ?></span>
        <span class="facts muted">
          <span><?= t_html('tokens.created_on', ['{date}' => time_tag($token['created'])]) ?></span>
          <span><?= $token['last_used'] === null
              ? e(t('tokens.never_used'))
              : t_html('tokens.used_on', ['{date}' => time_tag($token['last_used'])]) ?></span>
          <span><?= $token['expires'] === null
              ? e(t('tokens.no_expiry'))
              : t_html($token['expired'] ? 'tokens.expired_on' : 'tokens.expires_on', ['{date}' => e(utc_stamp($token['expires']))]) ?></span>
        </span>
      </div>
      <button type="button" command="show-modal" commandfor="revoke-<?= $token['id'] ?>" class="danger"><?= e(t('tokens.revoke')) ?></button>
    </article>
    <?php endforeach; ?>
    </div>
    <?php foreach ($tokens as $token): ?>
    <?= confirm_dialog(
        'revoke-' . $token['id'],
        t('tokens.revoke_title', ['name' => $token['name']]),
        t('tokens.revoke_text'),
        '<form method="post" action="tokens.php' . e(lang_param()) . '"><input type="hidden" name="csrf" value="' . e($csrf) . '">'
            . '<input type="hidden" name="id" value="' . $token['id'] . '">'
            . '<button type="submit" name="action" value="revoke" class="danger">' . e(t('tokens.revoke')) . '</button></form>'
    ) ?>
    <?php endforeach; ?>
    <?php endif; ?>
  </section>
<?= page_end('common') ?>
