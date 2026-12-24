<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
vary_language();

// Without authentication no secret has an owner, so there is no list to draw.
if (!auth_enabled()) {
    header('Location: index.php' . lang_param());
    exit;
}

$user = require_login();

$owner = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        header('Location: secrets.php' . lang_param());
        exit;
    }
    $id = field($_POST, 'id');
    $done = null;
    $swept = 0;
    if (field($_POST, 'action') === 'clear') {
        $swept = clear_finished($owner);
        $done = $swept > 0 ? 'cleared' : null;
    } elseif (field($_POST, 'action') === 'delete') {
        $done = delete_owned($owner, $id) ? 'deleted' : null;
    } elseif (field($_POST, 'action') === 'forget') {
        $done = forget_owned($owner, $id) ? 'forgotten' : null;
    }
    // Redirect after the write, so that reloading the page does not replay it.
    $query = array_filter([
        'lang' => isset($_GET['lang']) ? locale() : null,
        'page' => (int) field($_GET, 'page') > 1 ? (string) (int) field($_GET, 'page') : null,
        'done' => $done,
        'n' => $swept > 0 ? (string) $swept : null,
    ]);
    header('Location: secrets.php' . ($query === [] ? '' : '?' . http_build_query($query)));
    exit;
}

// $notice holds the sentence to display, already translated.
$notices = ['deleted' => 'secrets.deleted_notice', 'forgotten' => 'secrets.forgotten_notice'];
$done = field($_GET, 'done');
$notice = isset($notices[$done]) ? t($notices[$done]) : null;

// The sweep says how much it took away: clicking a button whose count has gone
// stale must not be silent about what actually happened.
if ($done === 'cleared') {
    $swept = max(0, (int) field($_GET, 'n'));
    $notice = $swept === 1 ? t('secrets.cleared_one') : t('secrets.cleared_many', ['count' => $swept]);
}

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
[$readCounts, $accessesOf] = accesses_of(array_column($secrets, 'id'));

$csrf = csrf_token();

// A page of this list, keeping the language it is being read in.
$pageLink = static fn (int $n): string
    => 'secrets.php?' . http_build_query(['page' => $n]) . lang_param('&');
$here = $pageLink($page);
?>
<?= page_start('secrets.page_title', $user, 'secrets') ?>
  <div class="page-head" id="inventory" data-owner="<?= $owner ?>" data-complete="<?= $pages === 1 ? 1 : 0 ?>">
    <div>
      <h1><?= e(t('secrets.heading')) ?></h1>
      <p class="muted"><?= e(t('secrets.intro')) ?></p>
    </div>
    <?php if ($finished > 0): ?>
    <form method="post" action="secrets.php<?= e(lang_param()) ?>" class="sweep">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <button type="submit" name="action" value="clear" class="quiet"><?= e(t('secrets.clear', ['count' => $finished])) ?></button>
    </form>
    <?php endif; ?>
  </div>

  <?php if ($notice !== null): ?>
  <p class="ok" id="notice" role="status"><?= e($notice) ?></p>
  <?php endif; ?>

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
    if ($secret['gone'] !== null) {
        $state = t('secrets.state_' . ($secret['gone_cause'] ?? 'deleted'));
    } elseif ($reads === 0) {
        $state = t('secrets.state_unread');
    } elseif ($reads === 1) {
        $state = t('secrets.state_read_one');
    } else {
        $state = t('secrets.state_read_many', ['count' => $reads]);
    }
    $accesses = $accessesOf[$secret['id']] ?? [];
    $gone = $secret['gone'] !== null;
  ?>
  <article class="secret<?= $gone ? ' gone' : '' ?>" aria-label="<?= e($secret['id']) ?>" data-id="<?= e($secret['id']) ?>">
    <details class="row" name="entry">
      <summary>
        <!-- The identifier is all there is to name an entry by: nothing
             the server knows describes the content. A title, if the creator
             gave one, is added by the script from this browser. It is also what appears in the link handed out, so it is what a
             creator can match against what they sent. No heading: some
             browsers strip the role of whatever a summary contains. -->
        <span class="what">
          <span class="ident"><?= e($secret['id']) ?></span>
          <span class="facts muted">
            <span><?= t_html('secrets.created', ['{date}' => time_tag((int) $secret['created'])]) ?></span>
            <?php if ($gone): ?>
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
                <td class="agent"><?= e($access['agent'] ?? t('secrets.unknown')) ?></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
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
<?= page_end('secrets') ?>
