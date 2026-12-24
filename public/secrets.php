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

// Deleting from the list is the owner's right, whereas the deletion link is the
// token holder's: neither grants the other. Ownership is checked inside the
// statement rather than before it, so an identifier belonging to somebody else
// simply matches nothing.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        header('Location: secrets.php' . lang_param());
        exit;
    }
    $id = field($_POST, 'id');
    $done = null;
    $swept = 0;
    if (field($_POST, 'action') === 'clear') {
        // Everything that is already at rest, whatever put it there. Live
        // secrets are protected by the same condition that protects a single
        // "remove from history": no ciphertext is destroyed here, only entries
        // whose secret is already gone.
        $stmt = db()->prepare('DELETE FROM pastes WHERE owner_id = ? AND gone IS NOT NULL');
        $stmt->execute([$user['id']]);
        $swept = $stmt->rowCount();
        $done = $swept > 0 ? 'cleared' : null;
    } elseif (field($_POST, 'action') === 'delete') {
        $stmt = db()->prepare(
            "UPDATE pastes SET payload = '', pwd = 0, gone = ?, gone_cause = 'deleted'
             WHERE id = ? AND owner_id = ? AND gone IS NULL"
        );
        $stmt->execute([time(), $id, $user['id']]);
        $done = $stmt->rowCount() > 0 ? 'deleted' : null;
    } elseif (field($_POST, 'action') === 'forget') {
        // Only an entry already at rest: forgetting a live secret would leave
        // its link working with nobody left to see what became of it.
        $stmt = db()->prepare('DELETE FROM pastes WHERE id = ? AND owner_id = ? AND gone IS NOT NULL');
        $stmt->execute([$id, $user['id']]);
        $done = $stmt->rowCount() > 0 ? 'forgotten' : null;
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
purge_expired();
forget_readers();

// Entries whose secret is gone — expired, deleted or read once. They pile up on
// their own as secrets expire, hence the sweep, which takes them all away
// whatever page is being looked at.
$stmt = db()->prepare(
    'SELECT COUNT(*) AS total, COUNT(gone) AS finished FROM pastes WHERE owner_id = ?'
);
$stmt->execute([$user['id']]);
['total' => $total, 'finished' => $finished] = $stmt->fetch();
$stmt->closeCursor();

// A page past the end shows the last one: deleting the only entry of a page, or
// sweeping, must not land on an empty list.
$perPage = max(1, (int) (config()['secrets_per_page'] ?? 50));
$pages = max(1, (int) ceil($total / $perPage));
$page = min($pages, max(1, (int) field($_GET, 'page')));

// Columns named one by one rather than "*": the payload is the one thing this
// page has no use for. "pwd" repeats a flag the payload carries in the clear —
// the reader has to be told before being asked for a password. Lifting it out
// of there meant reading every ciphertext to draw a list of dates; the copy
// says nothing more, and is wiped along with the payload.
//
// Bound as numbers rather than passed to execute(), which hands every parameter
// over as text: quoted, a LIMIT is a syntax error on MySQL.
$stmt = db()->prepare(
    'SELECT id, burn, created, expires, gone, gone_cause, pwd FROM pastes
      WHERE owner_id = ?
      ORDER BY created DESC, ' . sql('sequence') . ' DESC
      LIMIT ? OFFSET ?'
);
$stmt->bindValue(1, $user['id'], PDO::PARAM_INT);
$stmt->bindValue(2, $perPage, PDO::PARAM_INT);
$stmt->bindValue(3, ($page - 1) * $perPage, PDO::PARAM_INT);
$stmt->execute();
$secrets = $stmt->fetchAll();

// Everything known about the accesses to the entries of this page, in two
// queries rather than one per entry: over a network, those add up.
$readCounts = [];
$accessesOf = [];
if ($secrets !== []) {
    $ids = array_column($secrets, 'id');
    $marks = implode(', ', array_fill(0, count($ids), '?'));

    // Only served reads count towards "read n times": a replayed link that
    // found nothing is an event of its own, and it belongs in the log.
    //
    // "read_count" rather than "reads": MariaDB reserves that word, and a query
    // is not worth quoting identifiers over.
    $stmt = db()->prepare(
        "SELECT paste_id, COUNT(*) AS read_count FROM paste_reads
          WHERE outcome = 'served' AND paste_id IN ($marks) GROUP BY paste_id"
    );
    $stmt->execute($ids);
    $readCounts = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    // Bounded like the writing side, and for databases written before it was:
    // an entry flooded by a stranger must not turn its owner's page into a
    // thousand rows of their user agent.
    $stmt = db()->prepare(
        "SELECT paste_id, at, outcome, ip, agent FROM (
             SELECT paste_id, at, outcome, ip, agent, id,
                    ROW_NUMBER() OVER (PARTITION BY paste_id ORDER BY at DESC, id DESC) AS place
               FROM paste_reads WHERE paste_id IN ($marks)
         ) AS ranked
          WHERE place <= " . sql('integer', '?') . '
          ORDER BY at DESC, id DESC'
    );
    $stmt->execute([...$ids, config()['access_log_max']]);
    foreach ($stmt->fetchAll() as $access) {
        $accessesOf[$access['paste_id']][] = $access;
    }
}

$csrf = csrf_token();

// A page of this list, keeping the language it is being read in.
$pageLink = static fn (int $n): string
    => 'secrets.php?' . http_build_query(['page' => $n]) . lang_param('&');
$here = $pageLink($page);
?>
<!doctype html>
<html lang="<?= e(locale()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(t('secrets.page_title')) ?></title>
<link rel="stylesheet" href="assets/style.css">
</head>
<!-- The script is here for one job: rewriting the dates below into the reader's
     timezone. Everything it needs is in the page. -->
<body>
<main>
  <header>
    <h1>🔐 <?= e(t('secrets.heading')) ?></h1>
    <p class="muted"><?= e(t('secrets.intro')) ?></p>
    <nav class="actions">
      <a class="btn" href="index.php<?= e(lang_param()) ?>"><?= e(t('secrets.back')) ?></a>
    </nav>
  </header>

  <?php if ($notice !== null): ?>
  <p class="warn"><?= e($notice) ?></p>
  <?php endif; ?>

  <?php if ($secrets === []): ?>
  <p><?= e(t('secrets.empty')) ?></p>
  <?php endif; ?>

  <?php if ($finished > 0): ?>
  <form method="post" action="secrets.php<?= e(lang_param()) ?>" class="sweep">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <button type="submit" name="action" value="clear" class="quiet">
      <?= e(t('secrets.clear', ['count' => $finished])) ?>
    </button>
  </form>
  <?php endif; ?>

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
  ?>
  <article class="secret<?= $secret['gone'] !== null ? ' gone' : '' ?>">
    <!-- The identifier is all there is to name an entry by: nothing describes
         the content, not even a label the server could read. It is also what
         appears in the link handed out, so it is what a creator can match
         against what they sent. -->
    <h2 class="ident"><?= e($secret['id']) ?></h2>

    <p class="badges">
      <span class="badge state"><?= e($state) ?></span>
      <?php if ((int) $secret['burn'] === 1): ?>
      <span class="badge"><?= e(t('secrets.burn_badge')) ?></span>
      <?php endif; ?>
      <?php if ((int) $secret['pwd'] === 1): ?>
      <span class="badge"><?= e(t('secrets.password_badge')) ?></span>
      <?php endif; ?>
    </p>

    <ul class="facts muted">
      <li><?= t_html('secrets.created', ['{date}' => time_tag((int) $secret['created'])]) ?></li>
      <li>
        <?= $secret['expires'] === null
            ? e(t('secrets.expires_never'))
            : t_html('secrets.expires', ['{date}' => time_tag((int) $secret['expires'])]) ?>
      </li>
      <?php if ($secret['gone'] !== null): ?>
      <li><?= t_html('secrets.gone_on', ['{date}' => time_tag((int) $secret['gone'])]) ?></li>
      <?php endif; ?>
    </ul>

    <details>
      <summary><?= e(t('secrets.access_log', ['count' => count($accesses)])) ?></summary>
      <?php if ($accesses === []): ?>
      <p class="muted"><?= e(t('secrets.access_none')) ?></p>
      <?php else: ?>
      <div class="scroller">
        <table>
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
    </details>

    <form method="post" action="<?= e($here) ?>">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="id" value="<?= e($secret['id']) ?>">
      <?php if ($secret['gone'] === null): ?>
      <button type="submit" name="action" value="delete"><?= e(t('secrets.delete')) ?></button>
      <?php else: ?>
      <button type="submit" name="action" value="forget" class="quiet"><?= e(t('secrets.forget')) ?></button>
      <?php endif; ?>
    </form>
  </article>
  <?php endforeach; ?>

  <?php if ($pages > 1): ?>
  <nav class="actions pager">
    <?php if ($page > 1): ?>
    <a class="btn" rel="prev" href="<?= e($pageLink($page - 1)) ?>"><?= e(t('secrets.newer')) ?></a>
    <?php endif; ?>
    <span class="muted"><?= e(t('secrets.page', ['page' => $page, 'pages' => $pages])) ?></span>
    <?php if ($page < $pages): ?>
    <a class="btn" rel="next" href="<?= e($pageLink($page + 1)) ?>"><?= e(t('secrets.older')) ?></a>
    <?php endif; ?>
  </nav>
  <?php endif; ?>
</main>
<script src="assets/stashbin.js"></script>
</body>
</html>
