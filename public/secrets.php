<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();

// Without authentication no secret has an owner, so there is no list to draw.
if (!auth_enabled()) {
    header('Location: index.php' . lang_param());
    exit;
}

$user = require_login();

$owner = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // The page of the list it was asked from, past the first.
    $page = (int) field($_GET, 'page');
    // A closure in full: PHP 8.1 refuses "never" on an arrow function.
    $say = static function (string $message, array $vars = [], bool $refused = false) use ($page): never {
        leave_notice('secrets', $message, $vars, $refused, query: $page > 1 ? ['page' => $page] : []);
    };
    if (!check_csrf(field($_POST, 'csrf'))) {
        $say('notice.expired', refused: true);
    }
    $id = field($_POST, 'id');
    $action = field($_POST, 'action');
    if ($action === 'clear') {
        // How much it took away: the count on the button may have gone stale.
        $swept = clear_finished($owner);
        $say($swept === 1 ? 'secrets.cleared_one' : 'secrets.cleared_many', ['count' => $swept]);
    }
    if ($action === 'delete' && delete_owned($owner, $id)) {
        $say('secrets.deleted_notice');
    }
    if ($action === 'forget' && forget_owned($owner, $id)) {
        $say('secrets.forgotten_notice');
    }
    $say('notice.nothing_done', refused: true);
}

$notice = take_notice('secrets');

// Expiry is settled before the list is drawn, otherwise a secret whose time has
// passed would still be shown as live until somebody created another one.
run_purge('web');

['total' => $total, 'finished' => $finished] = count_owned($owner);

// A page past the end shows the last one: deleting the only entry of a page, or
// sweeping, must not land on an empty list.
$perPage = max(1, (int) (config()['secrets_per_page'] ?? 50));
$pages = max(1, (int) ceil($total / $perPage));
$page = min($pages, max(1, (int) field($_GET, 'page')));

$secrets = list_owned($owner, $page, $perPage);
$whole = field($_GET, 'log');
[$readCounts, $accessCounts, $accessesOf] = accesses_of(array_column($secrets, 'id'), $whole);
$most = config()['access_log_max'];

$csrf = csrf_token();

// A page of this list, keeping the language it is being read in.
$pageLink = static fn (int $n): string
    => 'secrets.php?' . http_build_query(['page' => $n]) . lang_param('&');
$here = $pageLink($page);
?>
<?= page_start('secrets.page_title', $user, 'secrets') ?>
  <div class="page-head">
    <div>
      <h1><?= e(t('secrets.heading')) ?></h1>
      <p class="muted"><?= e(t('secrets.intro')) ?></p>
    </div>
    <?php if ($finished > 0): ?>
    <button type="button" command="show-modal" commandfor="clear" class="quiet"><?= e(t('secrets.clear', ['count' => $finished])) ?></button>
    <?= confirm_dialog(
        'clear',
        t('secrets.clear_title'),
        t('secrets.clear_text'),
        '<form method="post" action="secrets.php' . e(lang_param()) . '">'
            . '<input type="hidden" name="csrf" value="' . e($csrf) . '">'
            . '<button type="submit" name="action" value="clear" class="danger">' . e(t('secrets.clear_confirm')) . '</button></form>'
    ) ?>
    <?php endif; ?>
  </div>

<?= notice_line($notice) ?>

  <?php if ($secrets === []): ?>
  <div class="card empty">
    <p><?= e(t('secrets.empty')) ?></p>
    <a class="btn" href="index.php<?= e(lang_param()) ?>"><?= e(t('nav.create')) ?></a>
  </div>
  <?php else: ?>
  <div class="list">
  <?php foreach ($secrets as $secret): ?>
  <?php
    $reads = (int) ($readCounts[$secret['id']] ?? 0);
    $accesses = $accessesOf[$secret['id']] ?? [];
    // Nothing is recorded past that.
    $recorded = (int) ($accessCounts[$secret['id']] ?? 0);
    $full = $most > 0 && $recorded >= $most;
    if ($secret['gone'] !== null) {
        $state = t('secrets.state_' . ($secret['gone_cause'] ?? 'deleted'));
    } elseif ($most === 0) {
        $state = t('secrets.state_unlogged');
    } elseif ($reads === 0) {
        $state = t('secrets.state_unread');
    } elseif ($reads === 1) {
        $state = t('secrets.state_read_one');
    } else {
        $state = t($full ? 'secrets.state_read_least' : 'secrets.state_read_many', ['count' => $reads]);
    }
    $gone = $secret['gone'] !== null;
  ?>
  <article class="secret<?= $gone ? ' gone' : '' ?>" id="s-<?= e($secret['id']) ?>" aria-label="<?= e($secret['id']) ?>">
    <details class="row" name="entry"<?= $whole === $secret['id'] ? ' open' : '' ?>>
      <summary>
        <!-- The identifier is all there is to name an entry by: nothing
             describes the content, not even a label the server could read. It
             is also what appears in the link handed out, so it is what a
             creator can match against what they sent. No heading: some
             browsers strip the role of whatever a summary contains. -->
        <span class="what">
          <span class="ident" translate="no"><?= e($secret['id']) ?></span>
          <span class="facts muted">
            <span><?= t_html('secrets.created', ['{date}' => time_tag((int) $secret['created'])]) ?></span>
            <?php if ($secret['gone_cause'] === 'expired'): ?>
            <span><?= t_html('secrets.expired_on', ['{date}' => time_tag((int) $secret['expires'])]) ?></span>
            <?php elseif ($gone): ?>
            <span><?= t_html('secrets.gone_on', ['{date}' => time_tag((int) $secret['gone'])]) ?></span>
            <?php elseif ($secret['expires'] === null): ?>
            <span><?= e(t('secrets.expires_never')) ?></span>
            <?php else: ?>
            <span><?= t_html('secrets.expires', ['{date}' => time_tag((int) $secret['expires'])]) ?></span>
            <?php endif; ?>
          </span>
        </span>
        <span class="badges">
          <?php if ((int) $secret['burn'] === 1): ?>
          <span class="badge"><?= e(t('secrets.burn_badge')) ?></span>
          <?php endif; ?>
          <?php if (!$gone && $secret['reads_left'] !== null): ?>
          <span class="badge"><?= e((int) $secret['reads_left'] === 1
              ? t('secrets.left_one')
              : t('secrets.left_many', ['count' => $secret['reads_left']])) ?></span>
          <?php endif; ?>
          <?php if ((int) $secret['pwd'] === 1): ?>
          <span class="badge"><?= e(t('secrets.password_badge')) ?></span>
          <?php endif; ?>
          <span class="badge state<?= !$gone && $reads > 0 ? ' strong' : '' ?>"><?= e($state) ?></span>
        </span>
      </summary>

      <div class="body">
        <?php if ($accesses === []): ?>
        <p class="muted"><?= e(t('secrets.access_none')) ?></p>
        <?php else: ?>
        <div class="scroller">
          <table class="log">
            <thead>
              <tr>
                <th><?= e(t('secrets.access_when')) ?></th>
                <th><?= e(t('secrets.access_outcome')) ?></th>
                <th><?= e(t('secrets.access_ip')) ?></th>
                <th><?= e(t('secrets.access_agent')) ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($accesses as $access): ?>
              <tr>
                <td class="stamp"><?= time_tag((int) $access['at']) ?></td>
                <td><?= e(t('secrets.outcome_' . $access['outcome'])) ?></td>
                <td class="stamp"><?= e($access['ip'] ?? t('secrets.unknown')) ?></td>
                <?php $browser = browser_name($access['agent']); ?>
                <td class="agent"><?php if ($browser === null): ?><?= e($access['agent'] ?? t('secrets.unknown')) ?><?php else: ?><details><summary><?= e($browser) ?></summary><?= e($access['agent']) ?></details><?php endif; ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <?php if (count($accesses) < min($recorded, $most)): ?>
        <p><a href="<?= e('secrets.php?' . http_build_query(['page' => $page, 'log' => $secret['id']]) . lang_param('&')) ?>#s-<?= e($secret['id']) ?>"><?= e(t('secrets.access_all', ['count' => $recorded])) ?></a></p>
        <?php endif; ?>
        <?php if ($full): ?>
        <p class="muted"><?= e(t('secrets.access_full', ['max' => $most])) ?></p>
        <?php endif; ?>
        <?php if ($reads > 0): ?>
        <p class="muted"><?= e(t('secrets.access_note')) ?></p>
        <?php endif; ?>
        <?php endif; ?>
        <form method="post" action="<?= e($here) ?>">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
          <input type="hidden" name="id" value="<?= e($secret['id']) ?>">
          <?php if ($gone): ?>
          <button type="submit" name="action" value="forget" class="quiet"><?= e(t('secrets.forget')) ?></button>
          <?php else: ?>
          <button type="submit" name="action" value="delete" class="danger"><?= e(t('secrets.delete')) ?></button>
          <?php endif; ?>
        </form>
      </div>
    </details>
  </article>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if ($pages > 1): ?>
  <nav class="actions pager">
    <?php if ($page > 1): ?>
    <a class="btn quiet" rel="prev" href="<?= e($pageLink($page - 1)) ?>"><?= e(t('secrets.newer')) ?></a>
    <?php endif; ?>
    <span class="muted"><?= e(t('secrets.page', ['page' => $page, 'pages' => $pages])) ?></span>
    <?php if ($page < $pages): ?>
    <a class="btn quiet" rel="next" href="<?= e($pageLink($page + 1)) ?>"><?= e(t('secrets.older')) ?></a>
    <?php endif; ?>
  </nav>
  <?php endif; ?>
<?= page_end('common') ?>
