<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
$user = require_admin();
$self = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        leave_notice('invitations', 'notice.expired', refused: true);
    }
    $action = field($_POST, 'action');
    if ($action === 'create' || $action === 'create-admin') {
        $name = trim(field($_POST, 'username'));
        if (!valid_username($name)) {
            leave_notice('invitations', 'users.bad_name', refused: true);
        }
        // Asked about first. The script does it in a dialog, whose button sends
        // the other action; without one, this page asks.
        if ($action === 'create' && field($_POST, 'admin') === '1') {
            leave_notice('invitations', 'invitations.admin_title', ['user' => $name]);
        }
        $id = create_account($name, admin: $action === 'create-admin');
        if ($id === null) {
            leave_notice('invitations', 'users.name_taken', ['user' => $name], refused: true);
        }
        $token = invite_account($self, $id);
        if ($token === null) {
            // No longer an administrator, since a moment ago.
            delete_account($id);
            leave_notice('invitations', 'notice.nothing_done', refused: true);
        }
        log_event("\"{$user['username']}\" created the account \"$name\"" . ($action === 'create-admin' ? ', an administrator' : ''));
        leave_notice('invitations', 'users.created', ['user' => $name], token: $token);
    }

    if ($action === 'send') {
        $link = field($_POST, 'link');
        $email = trim(field($_POST, 'email'));
        $outcome = email_invitation($link, $email, field($_POST, 'locale'));
        // The link stays on the page: a message can be lost, or refused.
        leave_notice(
            'invitations',
            "invitations.mail_$outcome",
            ['user' => field($_POST, 'user'), 'email' => $email],
            refused: $outcome !== 'sent',
            token: $outcome === 'bad_link' ? null : substr((string) strrchr($link, '#'), 1)
        );
    }

    $target = (int) field($_POST, 'id');
    $name = account_name($target);
    if ($name !== null && $action === 'invite') {
        $token = invite_account($self, $target);
        if ($token !== null) {
            log_event("\"{$user['username']}\" issued a link to choose the password of \"$name\"");
            leave_notice('invitations', 'users.invited', ['user' => $name], token: $token);
        }
    }
    // One's own link included: a reset somebody else asked for can be refused.
    if ($name !== null && $action === 'revoke' && revoke_invitation($target)) {
        log_event("\"{$user['username']}\" cancelled the link of \"$name\"");
        leave_notice('invitations', 'invitations.revoked', ['user' => $name]);
    }
    leave_notice('invitations', 'notice.nothing_done', refused: true);
}

$notice = take_notice('invitations');
$asked = null;
if (($notice['message'] ?? null) === 'invitations.admin_title') {
    [$asked, $notice] = [$notice['vars']['user'], null];
}
$invitations = list_invitations();
$csrf = csrf_token();
$path = isset($notice['token']) ? 'invite.php#' . $notice['token'] : null;
// Only a fallback: the script rewrites it from the address actually in use,
// which this server may not know behind a proxy.
$here = base_url();
?>
<?= page_start('invitations.page_title', $user, 'admin', languages: $path === null && $asked === null) ?>
  <h1><?= e(t('admin.heading')) ?></h1>
  <?= admin_tabs('invitations') ?>
  <?= notice_line($notice) ?>

  <?php if ($asked !== null): ?>
  <form method="post" action="invitations.php<?= e(lang_param()) ?>" id="ask-admin" class="card stack">
    <h2><?= e(t('users.promote_title', ['user' => $asked])) ?></h2>
    <p class="muted"><?= e(t('users.promote_text')) ?></p>
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="username" value="<?= e($asked) ?>">
    <div class="actions">
      <a class="btn quiet" href="invitations.php<?= e(lang_param()) ?>"><?= e(t('nav.cancel')) ?></a>
      <button type="submit" name="action" value="create-admin"><?= e(t('invitations.create')) ?></button>
    </div>
  </form>
  <?php endif; ?>

  <?php if ($path !== null): ?>
  <section id="invitation" class="card">
    <label for="invitation-link" id="invitation-link-label"><?= e(t('users.invitation_link', $notice['vars'])) ?></label>
    <div class="copy-row">
      <input type="text" id="invitation-link" name="link" form="send-invitation" readonly value="<?= e($here . $path) ?>" data-path="<?= e($path) ?>">
      <?= copy_button('invitation-link') ?>
      <button type="button" class="share quiet hidden" data-share="invitation-link"><?= e(t('create.share')) ?></button>
    </div>
    <p class="muted"><?= e(t('users.invitation_note', ['hours' => invitation_hours()])) ?></p>
    <?php if (mail_sender(config()) !== null): ?>
    <form method="post" action="invitations.php<?= e(lang_param()) ?>" id="send-invitation" class="stack">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="user" value="<?= e($notice['vars']['user']) ?>">
      <div class="options">
        <label><?= e(t('invitations.email')) ?>
          <input type="email" name="email" required maxlength="254" autocomplete="off" value="<?= $notice['refused'] ? e($notice['vars']['email'] ?? '') : '' ?>">
        </label>
        <label><?= e(t('invitations.locale')) ?>
          <select name="locale">
            <?php foreach (available_locales() as $locale): ?>
            <option value="<?= e($locale) ?>" <?= $locale === locale() ? 'selected' : '' ?>><?= e(language_name($locale)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <div class="actions">
        <button type="submit" name="action" value="send" class="quiet wide"><?= e(t('invitations.send')) ?></button>
      </div>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <form method="post" action="invitations.php<?= e(lang_param()) ?>" id="create-user" class="card stack">
    <h2><?= e(t('users.add_heading')) ?></h2>
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label><?= e(t('login.username')) ?>
      <input type="text" name="username" required maxlength="190" autocomplete="off" autocapitalize="none" spellcheck="false">
    </label>
    <label class="checkbox">
      <input type="checkbox" name="admin" value="1">
      <span><?= e(t('users.as_admin')) ?>
        <span class="muted"><?= e(t('users.as_admin_help')) ?></span></span>
    </label>
    <div class="actions">
      <button type="submit" name="action" value="create" class="wide<?= $path !== null || $asked !== null ? ' quiet' : '' ?>"><?= e(t('invitations.create')) ?></button>
    </div>
  </form>
  <?= confirm_dialog(
      'confirm-admin',
      t('invitations.admin_title'),
      t('users.promote_text'),
      '<button type="submit" form="create-user" name="action" value="create-admin">' . e(t('invitations.create')) . '</button>'
  ) ?>

  <section class="stack">
    <div>
      <h2><?= e(t('invitations.heading')) ?></h2>
      <p class="muted"><?= e(t('invitations.intro')) ?></p>
    </div>
    <?php if ($invitations === []): ?>
    <p class="card muted" id="no-invitation"><?= e(t('invitations.empty')) ?></p>
    <?php else: ?>
    <div class="list">
    <?php foreach ($invitations as $invitation): ?>
    <article class="line invitation" aria-label="<?= e($invitation['username']) ?>" data-state="<?= $invitation['state'] ?>">
      <div class="what">
        <span class="ident"><?= e($invitation['username']) ?></span>
        <span class="facts muted">
          <span><?= e(t($invitation['pending'] ? 'invitations.first' : 'invitations.reset')) ?></span>
          <span><?= $invitation['state'] === 'live'
              ? t_html('invitations.expires', ['{date}' => time_tag($invitation['expires'])])
              : e(t('invitations.' . $invitation['state'])) ?></span>
        </span>
      </div>
      <form method="post" action="invitations.php<?= e(lang_param()) ?>" class="actions">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="id" value="<?= $invitation['id'] ?>">
        <?php if (!$invitation['disabled'] && $invitation['id'] !== $self): ?>
        <button type="submit" name="action" value="invite" class="quiet"><?= e(t('invitations.renew')) ?></button>
        <?php endif; ?>
        <?php if ($invitation['expires'] !== null): ?>
        <button type="submit" name="action" value="revoke" class="danger"><?= e(t('invitations.revoke')) ?></button>
        <?php endif; ?>
      </form>
    </article>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
<?= page_end('invitations') ?>
