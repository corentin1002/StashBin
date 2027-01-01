// The reading page: fetches the ciphertext and decrypts it with the key the
// address carries after its "#".
import './common.js';
import { isRisky, open } from './content.js';
import { b64encode, canDecrypt, decryptPayload, isLinkKey } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { humanBytes, saveFile } from './files.js';
import { request, t } from './i18n.js';
import { offerLanguages } from './languages.js';
import { linkProof } from './link.js';
import { receive } from './receive.js';
import './arrived.js';

const params = new URLSearchParams(window.location.search);
const id = params.get('id');
// Without the full stop or the bracket a sentence left behind the link: whatever no
// key could hold, after one that is whole.
const urlKey = window.location.hash.slice(1).replace(/^([\w-]{43})[^\w-].*$/, '$1');

// How the server knows this page again, when its answer never arrived. Kept through a
// reload, and no further than this tab.
const reading = window.history.state?.reading ?? b64encode(crypto.getRandomValues(new Uint8Array(32)));
window.history.replaceState({ reading }, '');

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

// What the API answered. Asked for once, and opened with as many passwords as it
// takes: for a single-use secret, this page is then the only place where it is.
let data = null;
let asked = false;
let headers = {};
// Whether reading it uses it up, wholly or in part.
let counts = false;
const askFirst = (ev) => ev.preventDefault();

async function fetchSecret(burns) {
  sayStatus(t('receiving', { percent: 0 }));
  offerLanguages(false);
  asked = true;
  // Before asking: from here on, leaving can lose what nobody has read.
  if (burns) window.addEventListener('beforeunload', askFirst);
  const ask = () => receive('api.php?id=' + encodeURIComponent(id) + '&v=3', { headers }, (share) => {
    setText('status', t('receiving', { percent: Math.floor(share * 100) }));
  });
  try {
    data = await ask().catch(async (err) => {
      if (err.code !== 'network') throw err;
      // The same reading, which the server recognises: it costs nothing more.
      await new Promise((done) => { setTimeout(done, 1000); });
      return ask();
    });
  } catch (err) {
    window.removeEventListener('beforeunload', askFirst);
    asked = false;
    throw counts && err.code === 'network' ? Object.assign(err, { code: 'cut' }) : err;
  }
  sayStatus(t('decrypting'));
  hide('burn-confirm');
  if (data.burn) window.addEventListener('beforeunload', askFirst);
}

async function reveal(password) {
  const { text, files } = await openPayload(data.payload, password);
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
  // It is here: nothing has to be kept for us any longer.
  if (counts) {
    fetch('api.php?done=1&id=' + encodeURIComponent(id), { method: 'POST', headers, keepalive: true }).catch(() => {});
  }
}

// A password loses nothing by being tried again without the space picked up when it
// was copied, and with its accents composed the other way, as some systems type them.
function* spellings(typed) {
  const tried = new Set();
  for (const text of [typed, typed.trim()]) {
    for (const one of [text, text.normalize('NFC'), text.normalize('NFD')]) {
      if (!tried.has(one)) yield one;
      tried.add(one);
    }
  }
}

async function revealWith(typed) {
  let failure;
  for (const password of spellings(typed)) {
    try {
      return await reveal(password);
    } catch (err) {
      if (err.code === 'damaged') throw err;
      failure ??= err;
    }
  }
  throw failure;
}

// The password comes first: asking for the secret is what destroys it, and
// whoever does not have the password at hand must not lose it.
function askPassword(burns) {
  const field = document.getElementById('paste-password');
  show('password-prompt');
  document.getElementById('password-form').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    hide('decrypt-error');
    const btn = ev.target.querySelector('button[type="submit"]');
    btn.disabled = true;
    try {
      if (data === null) await fetchSecret(burns);
      await revealWith(field.value);
    } catch (err) {
      // Nothing has come: the form stays, and sends again.
      if (isCut(err)) fail(said(err));
      // Another password would open the same thing.
      else if (data === null || err.code === 'damaged') showError(err);
      else {
        setText('decrypt-error', t('bad_password'));
        show('decrypt-error');
        if (data.burn) sayStatus(t('burn_already_fetched'));
        else hide('status');
      }
    } finally {
      btn.disabled = false;
      // The button that was pressed lost the keyboard when it was turned off.
      if (!field.closest('.hidden')) {
        field.focus();
        field.select();
      }
    }
  });
}

async function fetchAndReveal(burns) {
  await fetchSecret(burns);
  try {
    await reveal('');
  } catch (err) {
    throw Object.assign(new Error(), { code: err.code === 'damaged' ? 'damaged' : 'wrong_key' });
  }
}

// The right link pasted over a damaged one: only what follows the "#" differs, and
// the browser does not load the page again by itself.
window.addEventListener('hashchange', () => {
  if (!asked) window.location.reload();
});

(async () => {
  // Said here rather than in the HTML: without this script there is nothing
  // to wait for, and a page that says "Loading…" for ever explains nothing.
  setText('status', t('loading'));
  // Nothing is asked of the server then, so nothing is recorded.
  const incomplete = (message) => {
    document.getElementById('log-notice')?.classList.add('hidden');
    fail(message);
  };
  if (!id || !urlKey) {
    incomplete(t('missing_key'));
    return;
  }
  // Both checks come before any request. Failing after the payload has been
  // fetched would destroy a single-use secret nobody got to read.
  if (!isLinkKey(urlKey)) {
    incomplete(t('damaged_key'));
    return;
  }
  if (!canDecrypt()) {
    fail(t('insecure_context'));
    return;
  }
  try {
    headers = { 'X-Link-Proof': await linkProof(urlKey), 'X-Reading': reading };
    const meta = await request('api.php?id=' + encodeURIComponent(id) + '&meta=1', { headers });

    counts = meta.burn || meta.left !== undefined;
    // Already confirmed, when this page was asking before it was loaded again.
    const counted = !meta.resumed && (meta.burn || meta.left > 1);
    if (counted) {
      // Every reading counts, and one opened by mistake is one less.
      if (!meta.burn) {
        setText('limited-warning', t('limited', { count: meta.left }));
        show('limited-warning');
        hide('burn-warning');
      }
      show('burn-confirm');
    }
    if (meta.pwd) {
      hide('status');
      hide('reveal');
      askPassword(meta.burn);
      // Not over a warning, which has to be read first.
      if (!counted) document.getElementById('paste-password').focus();
    } else if (counted) {
      hide('status');
      document.getElementById('reveal-btn').addEventListener('click', () => {
        hide('burn-confirm');
        fetchAndReveal(meta.burn).catch((err) => {
          showError(err);
          // The request may never have arrived: asking again costs nothing, and
          // says so if the secret is gone.
          if (isCut(err)) show('burn-confirm');
        });
      });
    } else {
      await fetchAndReveal(meta.burn);
    }
  } catch (err) {
    showError(err);
  }
})();

// What is said in full; anything else is an "Error: ..." line.
const SAID = { not_found: 'not_found', invalid_id: 'missing_key', wrong_link: 'wrong_key', wrong_key: 'wrong_key', damaged: 'damaged_content', network: 'network_error', cut: 'reading_cut' };

const isCut = (err) => err.code === 'network' || err.code === 'cut';

const said = (err) => (SAID[err.code] ? t(SAID[err.code]) : t('error', { error: err.message }));

function showError(err) {
  hide('password-prompt');
  hide('burn-confirm');
  fail(said(err));
}

function sayStatus(message, error = false) {
  setText('status', message);
  document.getElementById('status').className = error ? 'error' : '';
  show('status');
}

function fail(message) {
  sayStatus(message, true);
}
