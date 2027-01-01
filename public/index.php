<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
theme_headers();
$user = require_login();

// Before any output at all: csrf_token() opens the session, and session_start()
// can no longer set its cookie once the HTML header has been written. Without
// authentication, nothing else opens the session beforehand.
$csrf = csrf_token();

$rules = creation_rules(config());
$counts = reads_on_offer($rules['reads'], $rules['usual_reads']);
?>
<?= page_start(
    'create.page_title',
    $user,
    'index',
    'reading',
    '<meta name="csrf-token" content="' . e($csrf) . '">' . "\n"
) ?>
  <div>
    <h1><?= e(t('create.heading')) ?></h1>
    <p class="muted"><?= e(t('create.intro')) ?> <a href="about.php<?= e(lang_param()) ?>#advice" target="_blank" rel="noopener"><?= e(t('create.advice')) ?></a></p>
  </div>

  <?php if ($user === null): ?>
  <p class="muted"><?= e(t('create.no_auth_notice')) ?></p>
  <?php endif; ?>
  <noscript>
    <p class="warn"><?= e(t('create.noscript')) ?></p>
  </noscript>

  <?= unfinished_notice() ?>

  <!-- Not to be kept by the browser, which writes what is typed to its disk to open
       its tabs again. -->
  <form id="create-form" class="card stack" autocomplete="off">
    <p class="muted hidden" id="either"><?= e(t('create.either')) ?></p>
    <label><?= e(t('create.secret_label')) ?>
      <textarea id="secret" rows="10" required autocomplete="off" spellcheck="false" placeholder="<?= e(t('create.secret_placeholder')) ?>"></textarea>
    </label>

    <!-- Shown by the script. Without a name, the browser itself never sends it:
         a file only leaves encrypted, by the script. -->
    <div id="file-field" class="hidden">
      <span class="label" id="file-label"><?= e(t('create.file_label')) ?></span>
      <ul id="files" class="files" aria-labelledby="file-label"></ul>
      <template id="file-row">
        <li>
          <span><strong class="file-name" dir="ltr" translate="no"></strong> <span class="muted file-size"></span></span>
          <button type="button" class="quiet file-remove"><?= e(t('create.file_remove')) ?></button>
        </li>
      </template>
      <!-- Behind the button: the field itself only ever knows the last choice. -->
      <input type="file" id="file" multiple hidden data-max="<?= max_size() ?>">
      <button type="button" id="file-add" class="quiet" aria-describedby="file-limit file-error"><?= e(t('create.file_add')) ?></button>
      <p class="muted" id="file-limit"></p>
      <p class="error hidden" id="file-error" role="alert"></p>
    </div>

    <div class="options">
      <label><?= e(t('create.expire_label')) ?>
        <select id="expire"<?= $rules['longest'] === null ? '' : ' data-longest="' . $rules['longest'] . '"' ?>>
          <?php foreach ($rules['lifetimes'] as $key => $seconds): ?>
          <option value="<?= e($key) ?>" <?= $seconds === null ? 'data-forever' : '' ?> <?= (string) $key === $rules['default'] ? 'selected' : '' ?>><?= e(isset(strings()['expire.' . $key]) ? t('expire.' . $key) : (string) $key) ?></option>
          <?php endforeach; ?>
          <option value="custom"><?= e(t('expire.custom')) ?></option>
        </select>
      </label>
      <!-- Revealed by the script when "custom" is picked; hidden rather than
           absent, so that it needs no round trip to appear. Two native fields
           rather than one datetime-local: browsers give a calendar to the first
           and a clock to the second, where the combined control leaves the time
           to be typed. -->
      <div id="expire-at-field" class="options hidden">
        <label><?= e(t('create.expire_date_label')) ?>
          <input type="date" id="expire-date">
        </label>
        <label><?= e(t('create.expire_time_label')) ?>
          <input type="time" id="expire-time">
        </label>
      </div>
      <label><?= e(t('create.reads_label')) ?>
        <select id="reads">
          <?php if ($rules['reads'] === null): ?>
          <option value="" <?= $rules['usual_reads'] === null ? 'selected' : '' ?>><?= e(t('create.reads_unlimited')) ?></option>
          <?php endif; ?>
          <?php foreach ($counts as $count): ?>
          <option value="<?= $count ?>" <?= $count === $rules['usual_reads'] ? 'selected' : '' ?>><?= $count === 1 ? e(t('create.reads_one')) : $count ?></option>
          <?php endforeach; ?>
          <?php if ($rules['reads'] === null || count($counts) < $rules['reads']): ?>
          <option value="custom"><?= e(t('create.reads_custom')) ?></option>
          <?php endif; ?>
        </select>
      </label>
    </div>

    <!-- Disabled while hidden: a number left out of range would block the form
         without anybody seeing why. -->
    <label id="reads-custom-field" class="hidden"><?= e(t('create.reads_custom_label', ['max' => $rules['reads'] ?? 100])) ?>
      <input type="number" id="reads-custom" min="1" max="<?= $rules['reads'] ?? 100 ?>" step="1" inputmode="numeric" required disabled>
    </label>

    <p class="muted hidden" id="reads-help" role="status"><?= e(t('create.reads_help')) ?></p>
    <p class="warn hidden" id="reads-open" role="status"><?= e(t('create.reads_open')) ?></p>

    <p class="warn hidden" id="forever-warning" role="status"><?= e(t('create.forever_warning')) ?></p>

    <div>
      <label for="password" id="password-label"><?= e(t('create.password_label')) ?></label>
      <!-- A password typed once and never shown locks a secret nobody can
           open any more: the reader is told to enter one, not which one. -->
      <div class="field-row">
        <input type="password" id="password" autocomplete="new-password" autocapitalize="off" spellcheck="false" placeholder="<?= e(t('create.password_placeholder')) ?>">
        <?= reveal_button('password') ?>
      </div>
      <div class="buttons">
        <button type="button" id="password-new" class="quiet"><?= e(t('create.password_new')) ?></button>
        <!-- Once there is something to copy, typed or made up. -->
        <?= copy_button('password', 'quiet hidden') ?>
      </div>
      <!-- Shown along with the password it made up, which follows every change. -->
      <div id="password-options" class="hidden" role="group" aria-label="<?= e(t('create.password_options')) ?>">
        <label class="slider"><?= e(t('create.password_length')) ?>
          <input type="range" id="password-length" min="12" max="64" value="20">
          <output for="password-length">20</output>
        </label>
        <div class="choices">
          <?php foreach (['capitals' => true, 'digits' => true, 'symbols' => false] as $kind => $usual): ?>
          <label class="checkbox"><input type="checkbox" data-kind="<?= $kind ?>" <?= $usual ? 'checked' : '' ?>> <span><?= e(t("create.password_$kind")) ?></span></label>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <p class="error hidden" id="create-error" role="alert"></p>
    <p class="hidden" id="sign-in-again"><a href="login.php<?= e(lang_param()) ?>" target="_blank" rel="noopener"><?= e(t('create.sign_in_again')) ?></a></p>
    <div class="actions">
      <!-- Enabled by the script: pressed before it is there, on a slow network,
           the browser would load the page again and lose the text. -->
      <button type="submit" id="submit-btn" class="wide" disabled><?= e(t('create.submit')) ?></button>
    </div>
  </form>

  <section id="sending" class="card stack hidden" tabindex="-1" aria-labelledby="sending-title">
    <h2 id="sending-title"><?= e(t('create.sending_title')) ?></h2>
    <progress id="sending-bar" max="100" aria-labelledby="sending-step"></progress>
    <p id="sending-step" role="status"></p>
    <p class="muted"><?= e(t('create.sending_note')) ?></p>
  </section>

  <section id="result" class="card stack hidden">
    <p class="ok" id="created" tabindex="-1"><strong><?= e(t('create.done_title')) ?></strong> <?= e(t('create.done_note')) ?></p>
    <p id="result-limits"></p>
    <div>
      <label for="share-link" id="share-link-label"><?= e(t('create.share_link')) ?></label>
      <div class="copy-row">
        <input type="text" id="share-link" readonly autocomplete="off">
        <?= copy_button('share-link') ?>
        <button type="button" class="share quiet hidden" data-share="share-link"><?= e(t('create.share')) ?></button>
      </div>
      <!-- Folded: whoever sees the code has the link. Black on white in both
           themes, or many phones would not read it. -->
      <details class="fold" id="qr">
        <summary><?= e(t('create.qr')) ?></summary>
        <p class="muted"><?= e(t('create.qr_help')) ?></p>
        <svg id="qr-image" role="img" aria-label="<?= e(t('create.qr_image')) ?>" shape-rendering="crispEdges">
          <rect width="100%" height="100%" fill="#fff"></rect>
          <path id="qr-modules" fill="#000"></path>
        </svg>
      </details>
    </div>
    <div id="password-result" class="hidden">
      <label for="password-used" id="password-used-label"><?= e(t('view.password_label')) ?></label>
      <div class="copy-row">
        <input type="password" id="password-used" readonly aria-describedby="password-apart" autocomplete="off">
        <?= reveal_button('password-used') ?>
        <?= copy_button('password-used', 'quiet') ?>
      </div>
      <p class="muted" id="password-apart"><?= e(t('create.password_apart')) ?></p>
    </div>
    <?php if ($user === null): ?>
    <!-- Only without accounts: with them, it is one link too many to send by mistake,
         and the list of secrets does the same. -->
    <div>
      <label for="delete-link" id="delete-link-label"><?= e(t('create.delete_link')) ?></label>
      <div class="copy-row">
        <input type="text" id="delete-link" readonly autocomplete="off">
        <?= copy_button('delete-link', 'quiet') ?>
      </div>
    </div>
    <?php else: ?>
    <p class="muted"><?= t_html('create.delete_later', [
        '{link}' => '<a href="secrets.php' . e(lang_param()) . '">' . e(t('secrets.heading')) . '</a>',
    ]) ?></p>
    <?php endif; ?>
    <div class="actions">
      <button type="button" id="new-paste" class="quiet wide"><?= e(t('create.another')) ?></button>
    </div>
  </section>

  <?= confirm_dialog(
      'without-link',
      t('create.without_link_title'),
      t('create.without_link_text'),
      '<button type="button" id="without-link-go" class="danger">' . e(t('create.without_link_confirm')) . '</button>'
  ) ?>
<?= page_end('create') ?>
