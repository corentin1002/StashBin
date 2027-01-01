<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
$user = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!check_csrf(field($_POST, 'csrf'))) {
        leave_notice('admin', 'notice.expired', refused: true);
    }
    // Whoever presses the button has seen the time of the server just above it.
    trust_clock(time());
    [$wiped] = run_purge('web');
    leave_notice('admin', 'admin.purged', ['count' => $wiped]);
}

$notice = take_notice('admin');
$checks = health_checks(health_facts());
$worst = worst_level($checks);
$overview = instance_overview();
$settings = visible_settings();

$cron = last_milestone('purge_cron');
$web = last_milestone('purge_web');
$csrf = csrf_token();
?>
<?= page_start('admin.page_title', $user, 'admin') ?>
  <h1><?= e(t('admin.heading')) ?></h1>
  <?= admin_tabs('admin') ?>

<?= notice_line($notice) ?>

  <dl class="figures">
    <?php foreach (['live', 'finished', 'accesses', 'accounts'] as $name): ?>
    <div><dt><?= e(t('admin.' . $name)) ?></dt><dd><?= e((string) $overview[$name]) ?></dd><?php if ($name === 'live' && $overview['endless'] > 0): ?><dd class="muted" id="endless"><?= e(t('admin.endless', ['count' => $overview['endless']])) ?></dd><?php endif; ?></div>
    <?php endforeach; ?>
  </dl>

  <section class="card stack">
    <h2><?= e(t('admin.health')) ?></h2>
    <p id="verdict" class="verdict <?= $worst ?>"><?= e(t('admin.verdict_' . $worst)) ?></p>
    <?php $passed = array_filter($checks, static fn (array $check): bool => $check['level'] === 'ok'); ?>
    <?php if (count($passed) < count($checks)): ?>
    <?= check_list(by_severity(array_diff_key($checks, $passed))) ?>
    <?php endif; ?>
    <?php if ($passed !== []): ?>
    <details class="fold">
      <summary><?= e(t('admin.passed', ['count' => count($passed)])) ?></summary>
      <?= check_list($passed) ?>
    </details>
    <?php endif; ?>
  </section>

  <section class="card stack">
    <div>
      <h2><?= e(t('admin.background')) ?></h2>
      <p class="muted"><?= e(t('admin.background_intro')) ?></p>
    </div>
    <?php if ($checks['cron']['level'] !== 'ok'): ?>
    <div class="stack" id="cron-advice">
      <p><strong><?= e(t('admin.cron_heading')) ?></strong><br>
        <?= e(system_user() === null
            ? t('admin.cron_how')
            : t('admin.cron_how_user', ['user' => system_user()])) ?></p>
      <pre id="cron-line"><?= e(cron_line()) ?></pre>
      <div class="actions">
        <button type="button" class="copy" data-copy="cron-line"><?= e(t('admin.cron_copy')) ?></button>
      </div>
    </div>
    <?php endif; ?>
    <ul class="facts muted">
      <li id="clock"><?= t_html('admin.clock', ['{date}' => time_tag(time())]) ?></li>
      <li><?= t_html('admin.last_cron', ['{date}' => $cron === null ? e(t('admin.never')) : time_tag($cron)]) ?></li>
      <li><?= t_html('admin.last_web', ['{date}' => $web === null ? e(t('admin.never')) : time_tag($web)]) ?></li>
      <li id="overdue"><?= e(t('admin.overdue', ['count' => count_overdue()])) ?></li>
    </ul>
    <form method="post" action="admin.php<?= e(lang_param()) ?>">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <button type="submit" name="action" value="purge" class="quiet"><?= e(t('admin.purge_now')) ?></button>
    </form>
  </section>

  <section class="card">
    <details class="fold">
      <summary><?= e(t('admin.settings')) ?></summary>
      <p class="muted"><?= e(t('admin.settings_note')) ?></p>
      <div class="scroller"><table id="settings">
        <?php foreach (['php', 'engine', 'size'] as $name): ?>
        <tr><th scope="row"><?= e(t('admin.' . $name)) ?></th><td><?= e((string) $overview[$name]) ?></td></tr>
        <?php endforeach; ?>
        <?php foreach ($settings as $name => $value): ?>
        <tr><th scope="row"><code><?= e($name) ?></code></th><td><?= e($value) ?></td></tr>
        <?php endforeach; ?>
      </table></div>
    </details>
  </section>
<?= page_end('common') ?>
