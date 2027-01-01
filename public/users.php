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
        leave_notice('users', 'users.expired', refused: true);
    }
    $action = field($_POST, 'action');
    $target = (int) field($_POST, 'id');
    // Read first: a deleted account no longer has a name to report.
    $name = account_name($target);
    $waiting = in_array($action, ['demote', 'disable', 'delete', 'delete-all'], true) ? invited_by($target) : [];
    if ($name === null || !manage_account($self, $target, $action)) {
        leave_notice('users', 'users.nothing_done', refused: true);
    }
    log_event("\"{$user['username']}\" did \"$action\" on the account \"$name\"");
    leave_notice(
        'users',
        'users.done_' . strtr($action, '-', '_'),
        ['user' => $name],
        also: $waiting === [] ? [] : ['users.links_withdrawn', ['names' => implode(', ', $waiting)]]
    );
}

$notice = take_notice('users');
$accounts = list_accounts();
$csrf = csrf_token();
$sso = sso_settings(config())['label'] ?? 'SSO';

// The button of a dialog that acts on one account.
$confirm = static fn (int $id, string $action, string $label, string $class = ''): string
    => '<form method="post" action="users.php' . e(lang_param()) . '">'
    . '<input type="hidden" name="csrf" value="' . e($csrf) . '">'
    . '<input type="hidden" name="id" value="' . $id . '">'
    . '<button type="submit" name="action" value="' . $action . '" class="' . $class . '">' . e($label) . '</button></form>';
?>
<?= page_start('users.page_title', $user, 'admin') ?>
  <h1><?= e(t('admin.heading')) ?></h1>
  <?= admin_tabs('users') ?>

<?= notice_line($notice) ?>

  <div class="page-head">
    <p class="muted"><?= e(t('users.intro')) ?></p>
    <a class="btn" href="invitations.php<?= e(lang_param()) ?>"><?= e(t('users.add_heading')) ?></a>
  </div>

  <div class="list">
  <?php foreach ($accounts as $account): ?>
  <article class="account<?= $account['disabled'] ? ' gone' : '' ?>" aria-label="<?= e($account['username']) ?>">
    <details class="row" name="entry">
      <summary>
        <span class="what">
          <span class="ident"><?= e($account['username']) ?></span>
          <span class="facts muted">
            <span><?= $account['last_login'] === null
                ? e(t('users.never_seen'))
                : t_html('users.last_login', ['{date}' => time_tag($account['last_login'])]) ?></span>
            <span><?= e(t('users.secrets', ['live' => $account['live'], 'total' => $account['total']])) ?></span>
          </span>
        </span>
        <span class="badges">
          <?php if ($account['id'] === $self): ?><span class="badge"><?= e(t('users.you')) ?></span><?php endif; ?>
          <?php if ($account['admin']): ?><span class="badge strong"><?= e(t('users.admin_badge')) ?></span><?php endif; ?>
          <?php if ($account['source'] !== 'local'): ?><span class="badge"><?= e($account['source'] === 'sso' ? $sso : t('users.directory_badge')) ?></span><?php endif; ?>
          <?php if ($account['disabled']): ?><span class="badge"><?= e(t('users.disabled_badge')) ?></span><?php endif; ?>
          <?php if ($account['pending']): ?>
          <span class="badge"><?= e(t('users.invitation_' . $account['invitation'])) ?></span>
          <?php endif; ?>
        </span>
      </summary>

      <div class="body">
        <p class="muted"><?= t_html('secrets.created', ['{date}' => time_tag($account['created'])]) ?></p>
        <?php if ($account['id'] === $self): ?>
        <div class="actions"><a class="btn quiet" href="account.php<?= e(lang_param()) ?>"><?= e(t('nav.account')) ?></a></div>
        <?php else: ?>
        <form method="post" action="users.php<?= e(lang_param()) ?>" class="stack">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="id" value="<?= $account['id'] ?>">
          <div class="actions">
            <?php if (!$account['disabled'] && $account['source'] === 'local'): ?>
            <button type="submit" name="action" value="invite" formaction="invitations.php<?= e(lang_param()) ?>" class="quiet"><?= e(t($account['pending'] ? 'users.invite_again' : 'users.reset')) ?></button>
            <?php endif; ?>
            <?php if (company_names_admins($account['source'])): ?>
            <?php elseif ($account['admin']): ?>
            <button type="submit" name="action" value="demote" class="quiet"><?= e(t('users.demote')) ?></button>
            <?php else: ?>
            <button type="button" command="show-modal" commandfor="promote-<?= $account['id'] ?>" class="quiet"><?= e(t('users.promote')) ?></button>
            <?php endif; ?>
            <?php if (!$account['disabled'] && $account['tokens']): ?>
            <button type="button" command="show-modal" commandfor="disable-<?= $account['id'] ?>" class="quiet"><?= e(t('users.disable_ask')) ?></button>
            <?php else: ?>
            <button type="submit" name="action" value="<?= $account['disabled'] ? 'enable' : 'disable' ?>" class="quiet"><?= e(t($account['disabled'] ? 'users.enable' : 'users.disable')) ?></button>
            <?php endif; ?>
            <button type="button" command="show-modal" commandfor="delete-<?= $account['id'] ?>" class="danger"><?= e(t('users.delete')) ?></button>
          </div>
        </form>
        <?php if (!$account['admin']): ?>
        <?= confirm_dialog(
            'promote-' . $account['id'],
            t('users.promote_title', ['user' => $account['username']]),
            t('users.promote_text'),
            $confirm($account['id'], 'promote', t('users.promote_confirm'))
        ) ?>
        <?php endif; ?>
        <?php if (!$account['disabled'] && $account['tokens']): ?>
        <?= confirm_dialog(
            'disable-' . $account['id'],
            t('users.disable_title', ['user' => $account['username']]),
            t('users.disable_text'),
            $confirm($account['id'], 'disable', t('users.disable'))
        ) ?>
        <?php endif; ?>
        <?php
        // Nobody could delete them once the account is gone: it is asked now.
        $left = $account['live'] === 0 ? '' : t('users.delete_left', ['live' => $account['live'], 'endless' => $account['endless']]) . ' ';
        echo confirm_dialog(
            'delete-' . $account['id'],
            t('users.delete_title', ['user' => $account['username']]),
            $left . t($account['source'] === 'local' ? 'users.delete_warning' : 'users.delete_directory'),
            $account['live'] === 0
                ? $confirm($account['id'], 'delete', t('users.delete_confirm'), 'danger')
                : $confirm($account['id'], 'delete', t('users.delete_keep'), 'danger')
                    . $confirm($account['id'], 'delete-all', t('users.delete_all'), 'danger')
        );
        ?>
        <?php endif; ?>
      </div>
    </details>
  </article>
  <?php endforeach; ?>
  </div>
<?= page_end('common') ?>
