<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
?>
<?= page_start('view.page_title', width: 'reading') ?>
  <h1><?= e(t('view.heading')) ?></h1>

  <!-- Empty: "Loading…" is written by the script, so that a page without one
       does not promise something that will never arrive. -->
  <p id="status" role="status"></p>
  <noscript>
    <p class="warn"><?= e(t('view.noscript')) ?></p>
  </noscript>

  <?= unfinished_notice() ?>

  <section id="burn-confirm" class="card stack hidden">
    <p class="warn hidden" id="limited-warning"></p>
    <p class="warn" id="burn-warning"><?= t_html('view.burn_warning', [
        '{emphasis}' => '<strong>' . e(t('view.burn_emphasis')) . '</strong>',
    ]) ?></p>
    <div class="actions" id="reveal">
      <button type="button" id="reveal-btn" class="wide"><?= e(t('view.reveal')) ?></button>
    </div>
  </section>

  <section id="password-prompt" class="card hidden">
    <form id="password-form" class="stack">
      <p><?= e(t('view.password_required')) ?></p>
      <div>
        <label for="paste-password" id="paste-password-label"><?= e(t('view.password_label')) ?></label>
        <div class="field-row">
          <input type="password" id="paste-password" required autocomplete="off" autocapitalize="off" spellcheck="false">
          <?= reveal_button('paste-password') ?>
        </div>
      </div>
      <p class="error hidden" id="decrypt-error" role="alert"></p>
      <div class="actions">
        <button type="submit" class="wide"><?= e(t('view.reveal')) ?></button>
      </div>
    </form>
  </section>

  <section id="content" class="stack hidden" tabindex="-1" aria-label="<?= e(t('view.heading')) ?>">
    <p class="warn hidden" id="burned-notice"><?= e(t('view.burned_notice')) ?></p>
    <p class="muted hidden" id="left-notice"></p>
    <!-- Never hidden here: a script kept from an older version would not show
         it, over a secret it has just destroyed. -->
    <div id="text-content" class="stack">
      <!-- A browser that translates the page would change it, and send it away. -->
      <pre id="secret-text" translate="no"></pre>
      <div class="actions">
        <button type="button" class="copy wide" data-copy="secret-text"><?= e(t('view.copy_content')) ?></button>
      </div>
    </div>
    <div id="file-content" class="card stack hidden">
      <h2 id="file-heading"></h2>
      <p class="muted"><?= e(t('view.file_unchecked')) ?></p>
      <ul id="files" class="files" aria-labelledby="file-heading"></ul>
      <template id="file-row">
        <li>
          <span><strong class="file-name" dir="ltr" translate="no"></strong> <span class="muted file-size"></span></span>
          <button type="button" class="file-save"><?= e(t('view.file_save')) ?></button>
          <p class="error hidden file-risky"><?= e(t('view.file_risky')) ?></p>
        </li>
      </template>
    </div>
  </section>

  <?php if (auth_enabled()): ?>
  <p class="muted" id="log-notice"><?= e(t('view.log_notice')) ?></p>
  <?php endif; ?>
<?= page_end('view') ?>
