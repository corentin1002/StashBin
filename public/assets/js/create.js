// The creation page: encrypts, sends the ciphertext, shows the two links.
import { nameReveal } from './common.js';
import { contentLimit, requestSize, seal } from './bundle.js';
import { canDecrypt } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { humanBytes } from './files.js';
import { request, t } from './i18n.js';
import { offerLanguages } from './languages.js';

const createForm = document.getElementById('create-form');
const secret = document.getElementById('secret');
const expire = document.getElementById('expire');
const reads = document.getElementById('reads');
const expireAtField = document.getElementById('expire-at-field');
const expireDate = document.getElementById('expire-date');
const expireTime = document.getElementById('expire-time');

const pad = (n) => String(n).padStart(2, '0');
const dateValue = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const timeValue = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;

/** The instant the two fields denote, in seconds, or NaN if either is empty. */
function chosenInstant() {
  if (!expireDate.value || !expireTime.value) return NaN;
  return Math.floor(new Date(`${expireDate.value}T${expireTime.value}`).getTime() / 1000);
}

/** Between one and two minutes from now: the fields have no seconds, and what is
 *  offered must still be ahead once the form is sent. */
function nextMinute() {
  const d = new Date(Date.now() + 120000);
  d.setSeconds(0, 0);
  return d;
}

function syncExpiry() {
  // Read off the option: config.php names the lifetimes, "never" included.
  const forever = expire.selectedOptions[0].hasAttribute('data-forever');
  document.getElementById('forever-warning').classList.toggle('hidden', !forever);
  const custom = expire.value === 'custom';
  expireAtField.classList.toggle('hidden', !custom);
  expireDate.required = custom;
  expireTime.required = custom;
  if (!custom) return;
  // Filled with the time it is, so that only what matters has to be changed,
  // and refreshed whenever the fields are empty or already behind the clock:
  // a form left open for an hour must not offer an instant already past.
  const soon = nextMinute();
  if (!(chosenInstant() > Date.now() / 1000)) {
    expireDate.value = dateValue(soon);
    expireTime.value = timeValue(soon);
  }
  expireDate.min = dateValue(soon);
}

// Offered by the script, so that a page served with an older one never shows a
// field whose file would be left out without a word.
const fileInput = document.getElementById('file');
const maxSize = Number(fileInput.dataset.max);
show('file-field');
show('either');

const chosenFile = () => fileInput.files[0] ?? null;

// Told as soon as it is picked, not once the rest is filled in.
function syncFile() {
  const file = chosenFile();
  secret.required = file === null;
  secret.setCustomValidity('');
  document.getElementById('file-remove').classList.toggle('hidden', file === null);
  let problem = '';
  if (file !== null && file.size === 0) problem = t('file_empty');
  // Before reading it: a file of several gigabytes would freeze the page.
  else if (file !== null && requestSize({ text: '', file }) > maxSize) problem = tooLarge();
  setText('file-error', problem);
  document.getElementById('file-error').classList.toggle('hidden', problem === '');
  return problem;
}

const tooLarge = () => t('file_too_large', { max: humanBytes(contentLimit(maxSize)) });

async function readFile() {
  const file = chosenFile();
  if (file === null) return null;
  let bytes;
  try {
    bytes = new Uint8Array(await file.arrayBuffer());
  } catch {
    // Moved, changed or deleted since it was picked, or a folder.
    throw new Error(t('file_unreadable'));
  }
  // Some browsers read what the file holds now, not when it was picked.
  if (bytes.length === 0) throw new Error(t('file_empty'));
  return { name: file.name, bytes, size: bytes.length };
}

const untouched = () => secret.value === '' && chosenFile() === null;

// Still hidden once the links are shown: the fields are only emptied later.
const syncLanguages = () => offerLanguages(untouched());
secret.addEventListener('input', syncLanguages);
// The browser would only ask for the text, when a file does as well.
secret.addEventListener('invalid', () => secret.setCustomValidity(t('need_one')));
secret.addEventListener('input', () => secret.setCustomValidity(''));
fileInput.addEventListener('change', () => {
  syncFile();
  syncLanguages();
});
document.getElementById('file-remove').addEventListener('click', () => {
  fileInput.value = '';
  syncFile();
  syncLanguages();
  fileInput.focus();
});
// Some browsers put a file back in place when the page is reloaded.
syncFile();
syncLanguages();

// A reload empties the form, and a pull of the finger is enough on a phone.
window.addEventListener('beforeunload', (ev) => {
  if (!untouched() && !createForm.classList.contains('hidden')) ev.preventDefault();
});

expire.addEventListener('change', syncExpiry);
syncExpiry();

const syncReads = () => document.getElementById('reads-help').classList.toggle('hidden', reads.value === '');
reads.addEventListener('change', syncReads);
syncReads();

createForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  hide('create-error');
  if (syncFile() !== '') {
    fileInput.focus();
    return;
  }
  const btn = document.getElementById('submit-btn');
  const label = btn.textContent;
  btn.disabled = true;
  btn.textContent = t('encrypting');
  try {
    // The instant is read before anything is encrypted: a date already past
    // is the visitor's mistake to fix, not work to throw away afterwards.
    let expiresAt = null;
    if (expire.value === 'custom') {
      expiresAt = chosenInstant();
      if (!Number.isFinite(expiresAt) || expiresAt * 1000 <= Date.now()) {
        // Put the fields back on a usable instant rather than leave the
        // visitor to work out which of the two is at fault.
        syncExpiry();
        throw new Error(t('bad_expiry'));
      }
    }

    if (!canDecrypt()) throw new Error(t('insecure_context'));

    const content = { text: secret.value, file: await readFile() };
    if (requestSize(content) > maxSize) throw new Error(tooLarge());
    const password = document.getElementById('password').value;
    const { urlKey, payload } = await seal(content, password);

    const data = await request('api.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content,
      },
      body: JSON.stringify({
        payload,
        expire: expire.value,
        expires_at: expiresAt,
        max_reads: reads.value === '' ? null : Number(reads.value),
      }),
    });

    const base = new URL('view.php', window.location.href);
    document.getElementById('share-link').value =
      base.href + '?id=' + data.id + '#' + urlKey;
    document.getElementById('delete-link').value =
      new URL('delete.php', window.location.href).href +
      '?id=' + data.id + '#' + data.delete_token;

    createForm.classList.add('hidden');
    show('result');
    // What was being used is gone from the page: without this the keyboard
    // starts over from the top, and a screen reader says nothing.
    document.getElementById('created').focus();
  } catch (err) {
    const expired = err.code === 'unauthorized' || err.code === 'bad_csrf';
    setText('create-error', expired ? t('session_expired') : t('create_failed', { error: err.message }));
    show('create-error');
  } finally {
    btn.disabled = false;
    btn.textContent = label;
  }
});

document.getElementById('new-paste').addEventListener('click', () => {
  secret.value = '';
  fileInput.value = '';
  syncFile();
  syncLanguages();
  // Emptied and hidden again: the next password starts under the same
  // protection as the first, whatever the previous one was revealed as.
  const password = document.getElementById('password');
  password.value = '';
  password.type = 'password';
  nameReveal(document.querySelector('button.reveal[data-reveal="password"]'), false);
  reads.value = '';
  syncReads();
  syncExpiry();
  hide('result');
  createForm.classList.remove('hidden');
  secret.focus();
});
