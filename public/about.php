<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();

$user = auth_enabled() ? current_user() : null;
?>
<?= page_start('about.page_title', $user, 'about', 'reading') ?>
  <h1><?= e(t('about.heading')) ?></h1>

  <section class="card stack">
    <h2><?= e(t('about.purpose_heading')) ?></h2>
    <p><?= e(t('about.purpose')) ?></p>
    <ul>
      <li><?= e(t('about.encrypted')) ?></li>
      <li><?= e(t(auth_enabled() ? 'about.accounts' : 'about.open')) ?></li>
      <li><?= e(t('about.recorded')) ?></li>
      <?php if (server_encryption(config())): ?>
      <li><?= e(t('about.server_encryption')) ?></li>
      <?php endif; ?>
    </ul>
  </section>

  <section class="card stack" id="advice">
    <h2><?= e(t('about.advice_heading')) ?></h2>
    <ul>
      <?php foreach (['reads', 'password', auth_enabled() ? 'mistake' : 'mistake_open', 'retry', 'received'] as $advice): ?>
      <li><?= e(t("about.advice_$advice")) ?></li>
      <?php endforeach; ?>
    </ul>
  </section>

  <section class="card stack" id="install">
    <h2><?= e(t('about.install_heading')) ?></h2>
    <p><?= e(t('about.install')) ?></p>
    <ul>
      <li><?= e(t('about.install_android')) ?></li>
      <li><?= e(t('about.install_ios')) ?></li>
    </ul>
    <button type="button" class="hidden" data-install><?= e(t('nav.install')) ?></button>
  </section>

  <section class="card stack">
    <h2><?= e(t('about.source_heading')) ?></h2>
    <?php // Not told to strangers: a version says which known flaws to try.
    if ($user !== null || !auth_enabled()): ?>
    <p><?= t_html('about.version', [
        '{version}' => '<a href="' . PROJECT_URL . '/releases/tag/' . STASHBIN_VERSION . '" rel="noopener">' . STASHBIN_VERSION . '</a>',
    ]) ?></p>
    <?php endif; ?>
    <p><?= t_html('about.licence', [
        '{licence}' => '<a href="' . PROJECT_URL . '/blob/main/LICENSE" rel="noopener">MIT</a>',
    ]) ?></p>
    <p><?= t_html('about.source', [
        '{github}' => '<a href="' . PROJECT_URL . '" rel="noopener">GitHub</a>',
        '{security}' => '<a href="' . PROJECT_URL . '/security/policy" rel="noopener">' . e(t('about.security')) . '</a>',
    ]) ?></p>
    <p class="muted"><?= t_html('about.inspired', [
        '{privatebin}' => '<a href="https://github.com/PrivateBin/PrivateBin" rel="noopener">PrivateBin</a>',
    ]) ?></p>
  </section>
<?= page_end('common') ?>
