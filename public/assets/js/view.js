// The reading page: fetches the ciphertext and decrypts it with the key the
// address carries after its "#".
import './common.js';
import { isRisky, open } from './content.js';
import { canDecrypt, decryptPayload, isLinkKey } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { humanBytes, saveFile } from './files.js';
import { request, t } from './i18n.js';
import { offerLanguages } from './languages.js';

const params = new URLSearchParams(window.location.search);
const id = params.get('id');
const urlKey = window.location.hash.slice(1);

// The first format held a text and nothing else. Programs still write it.
async function openPayload(payload, password) {
  if (payload.v > 1) return open(payload, urlKey, password);
  return { text: await decryptPayload(payload, urlKey, password), files: [] };
}

function showFiles(files) {
  setText('file-heading', files.length === 1 ? t('file_one') : t('file_many', { count: files.length }));
  document.getElementById('files').replaceChildren(...files.map((file, rank) => {
    const row = document.getElementById('file-row').content.cloneNode(true);
    const [name, save] = [row.querySelector('.file-name'), row.querySelector('.file-save')];
    name.textContent = file.name;
    row.querySelector('.file-size').textContent = humanBytes(file.bytes.length);
    row.querySelector('.file-risky').classList.toggle('hidden', !isRisky(file.name));
    name.id = `file-name-${rank}`;
    save.id = `file-save-${rank}`;
    save.setAttribute('aria-labelledby', `${save.id} ${name.id}`);
    save.classList.toggle('quiet', files.length > 1);
    save.addEventListener('click', () => saveFile(file));
    return row;
  }));
  // One filled button a page: a file is what cannot be had by selecting it.
  document.querySelector('[data-copy="secret-text"]').classList.toggle('quiet', files.length === 1);
  show('file-content');
}

async function fetchAndDecrypt() {
  setText('status', t('decrypting'));
  document.getElementById('status').className = '';
  const data = await request('api.php?id=' + encodeURIComponent(id) + '&v=3');
  const payload = data.payload;

  const tryDecrypt = async (password) => {
    const { text, files } = await openPayload(payload, password);
    hide('status');
    hide('password-prompt');
    setText('secret-text', text);
    // A program may have encrypted nothing at all: an empty frame says so.
    if (text === '' && files.length > 0) hide('text-content');
    if (files.length > 0) showFiles(files);
    if (data.burn) show('burned-notice');
    if (data.left > 0) {
      setText('left-notice', data.left === 1 ? t('left_one') : t('left_many', { count: data.left }));
      show('left-notice');
    }
    show('content');
    // The button that was pressed to get here is gone: see create.js.
    document.getElementById('content').focus();
  };

  // This page is now the only place where the secret exists.
  if (data.burn) window.addEventListener('beforeunload', (ev) => ev.preventDefault());

  if (payload.pwd) {
    hide('status');
    show('password-prompt');
    document.getElementById('paste-password').focus();
    document.getElementById('password-form').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      hide('decrypt-error');
      const btn = ev.target.querySelector('button[type="submit"]');
      btn.disabled = true;
      try {
        await tryDecrypt(document.getElementById('paste-password').value);
      } catch (err) {
        // Another password would open the same thing.
        if (err.code === 'damaged') {
          showError(err);
          return;
        }
        setText('decrypt-error', t('bad_password'));
        show('decrypt-error');
      } finally {
        btn.disabled = false;
      }
    });
    if (data.burn) {
      setText('status', t('burn_already_fetched'));
      show('status');
    }
  } else {
    try {
      await tryDecrypt('');
    } catch (err) {
      throw Object.assign(new Error(), { code: err.code === 'damaged' ? 'damaged' : 'wrong_key' });
    }
  }
}

(async () => {
  // Said here rather than in the HTML: without this script there is nothing
  // to wait for, and a page that says "Loading…" for ever explains nothing.
  setText('status', t('loading'));
  if (!id || !urlKey) {
    fail(t('missing_key'));
    return;
  }
  // Both checks come before any request. Failing after the payload has been
  // fetched would destroy a single-use secret nobody got to read.
  if (!isLinkKey(urlKey)) {
    fail(t('damaged_key'));
    return;
  }
  if (!canDecrypt()) {
    fail(t('insecure_context'));
    return;
  }
  try {
    const meta = await request('api.php?id=' + encodeURIComponent(id) + '&meta=1');

    if (meta.burn || meta.left > 1) {
      // Every reading counts, and one opened by mistake is one less.
      if (!meta.burn) {
        setText('limited-warning', t('limited', { count: meta.left }));
        show('limited-warning');
        hide('burn-warning');
      }
      hide('status');
      show('burn-confirm');
      if (meta.pwd) show('password-ahead');
      document.getElementById('reveal-btn').addEventListener('click', () => {
        hide('burn-confirm');
        offerLanguages(false);
        fetchAndDecrypt().catch((err) => {
          showError(err);
          // The request may never have arrived: asking again costs nothing, and
          // says so if the secret is gone.
          if (err.code === 'network') show('burn-confirm');
        });
      });
    } else {
      await fetchAndDecrypt();
    }
  } catch (err) {
    showError(err);
  }
})();

// What is said in full; anything else is an "Error: ..." line.
const SAID = { not_found: 'not_found', invalid_id: 'missing_key', wrong_key: 'wrong_key', damaged: 'damaged_content', network: 'network_error' };

function showError(err) {
  hide('password-prompt');
  fail(SAID[err.code] ? t(SAID[err.code]) : t('error', { error: err.message }));
}

function fail(message) {
  setText('status', message);
  document.getElementById('status').className = 'error';
  show('status');
}
