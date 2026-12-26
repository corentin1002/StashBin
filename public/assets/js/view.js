// The reading page: fetches the ciphertext and decrypts it with the key the
// address carries after its "#".
import './common.js';
import { canDecrypt, decryptPayload, isLinkKey } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { apiError, t } from './i18n.js';
import { offerLanguages } from './languages.js';

const params = new URLSearchParams(window.location.search);
const id = params.get('id');
const urlKey = window.location.hash.slice(1);

async function fetchAndDecrypt() {
  setText('status', t('decrypting'));
  show('status');
  const res = await fetch('api.php?id=' + encodeURIComponent(id));
  const data = await res.json();
  if (!res.ok) throw apiError(data);
  const payload = data.payload;

  const tryDecrypt = async (password) => {
    const text = await decryptPayload(payload, urlKey, password);
    hide('status');
    hide('password-prompt');
    setText('secret-text', text);
    if (data.burn) show('burned-notice');
    show('content');
    // The button that was pressed to get here is gone: see create.js.
    document.getElementById('content').focus();
  };

  if (payload.pwd) {
    hide('status');
    show('password-prompt');
    document.getElementById('password-form').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      hide('decrypt-error');
      try {
        await tryDecrypt(document.getElementById('paste-password').value);
      } catch {
        setText('decrypt-error', t('bad_password'));
        show('decrypt-error');
      }
    });
    if (data.burn) {
      setText('status', t('burn_already_fetched'));
      show('status');
    }
  } else {
    await tryDecrypt('');
  }
}

(async () => {
  // Said here rather than in the HTML: without this script there is nothing
  // to wait for, and a page that says "Loading…" for ever explains nothing.
  setText('status', t('loading'));
  if (!id || !urlKey) {
    setText('status', t('missing_key'));
    return;
  }
  // Both checks come before any request. Failing after the payload has been
  // fetched would destroy a single-use secret nobody got to read.
  if (!isLinkKey(urlKey)) {
    setText('status', t('damaged_key'));
    return;
  }
  if (!canDecrypt()) {
    setText('status', t('insecure_context'));
    return;
  }
  try {
    const metaRes = await fetch('api.php?id=' + encodeURIComponent(id) + '&meta=1');
    const meta = await metaRes.json();
    if (!metaRes.ok) throw apiError(meta);

    if (meta.burn) {
      hide('status');
      show('burn-confirm');
      document.getElementById('reveal-btn').addEventListener('click', () => {
        hide('burn-confirm');
        offerLanguages(false);
        fetchAndDecrypt().catch(showError);
      }, { once: true });
    } else {
      await fetchAndDecrypt();
    }
  } catch (err) {
    showError(err);
  }
})();

function showError(err) {
  hide('password-prompt');
  setText('status',
    err.code === 'not_found'
      ? t('not_found')
      : t('error', { error: err.message }));
  show('status');
}
