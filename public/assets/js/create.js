// The creation page: encrypts, sends the ciphertext, shows the two links.
import './common.js';
import { MOST_FILES, contentLimit, requestSize, seal } from './content.js';
import { b64encode, canDecrypt } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { humanBytes } from './files.js';
import { t } from './i18n.js';
import { offerLanguages } from './languages.js';
import { linkProof } from './link.js';
import { clearPassword, fill } from './password.js';
import { qrModules } from './qr.js';
import { upload } from './upload.js';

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

// The longest a secret may last here, in seconds, or NaN when nothing says so.
const longest = Number(expire.dataset.longest ?? NaN);
const latest = () => new Date(Date.now() + longest * 1000);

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
  if (longest) expireDate.max = dateValue(latest());
}

// Offered by the script, so that a page served with an older one never shows a
// field whose files would be left out without a word.
const fileInput = document.getElementById('file');
const fileAdd = document.getElementById('file-add');
const maxSize = Number(fileInput.dataset.max);
show('file-field');
show('either');

// Kept here rather than in the field, which forgets the previous ones every time
// it is used: files are often in several folders.
let chosen = [];

const tooLarge = () => t('file_too_large', { max: humanBytes(contentLimit(maxSize)) });

// Told as soon as they are picked, not once the rest is filled in.
function syncFiles() {
  secret.required = chosen.length === 0;
  secret.setCustomValidity('');
  const total = chosen.reduce((sum, file) => sum + file.size, 0);
  setText('file-limit', t(chosen.length === 0 ? 'file_limit' : 'file_used', {
    used: humanBytes(total), max: humanBytes(contentLimit(maxSize)),
  }));
  document.getElementById('files').replaceChildren(...chosen.map((file, rank) => {
    const row = document.getElementById('file-row').content.cloneNode(true);
    const [name, remove] = [row.querySelector('.file-name'), row.querySelector('.file-remove')];
    name.textContent = file.name;
    row.querySelector('.file-size').textContent = humanBytes(file.size);
    name.id = `file-name-${rank}`;
    remove.id = `file-remove-${rank}`;
    remove.setAttribute('aria-labelledby', `${remove.id} ${name.id}`);
    remove.addEventListener('click', () => {
      chosen = chosen.filter((other) => other !== file);
      syncFiles();
      syncLanguages();
      // The button that had the keyboard is gone.
      fileAdd.focus();
    });
    return row;
  }));
  let problem = '';
  const empty = chosen.find((file) => file.size === 0);
  if (chosen.length > MOST_FILES) problem = t('file_too_many', { max: MOST_FILES });
  else if (empty) problem = t('file_empty', { name: empty.name });
  // Before reading them: several gigabytes would freeze the page.
  else if (chosen.length > 0 && requestSize({ text: '', files: chosen }) > maxSize) problem = tooLarge();
  setText('file-error', problem);
  document.getElementById('file-error').classList.toggle('hidden', problem === '');
  return problem;
}

async function readFiles() {
  const files = [];
  for (const file of chosen) {
    let bytes;
    try {
      bytes = new Uint8Array(await file.arrayBuffer());
    } catch {
      // Moved, changed or deleted since it was picked, or a folder.
      throw new Error(t('file_unreadable', { name: file.name }));
    }
    // Some browsers read what the file holds now, not when it was picked.
    if (bytes.length === 0) throw new Error(t('file_empty', { name: file.name }));
    files.push({ name: file.name, bytes, size: bytes.length });
  }
  return files;
}

const untouched = () => secret.value === '' && chosen.length === 0;

// Still hidden once the links are shown: the fields are only emptied later.
const syncLanguages = () => offerLanguages(untouched());
secret.addEventListener('input', syncLanguages);
// The browser would only ask for the text, when a file does as well.
secret.addEventListener('invalid', () => secret.setCustomValidity(t('need_one')));
secret.addEventListener('input', () => secret.setCustomValidity(''));
fileAdd.addEventListener('click', () => fileInput.click());
fileInput.addEventListener('change', () => {
  const same = (a, b) => a.name === b.name && a.size === b.size && a.lastModified === b.lastModified;
  for (const file of fileInput.files) {
    if (!chosen.some((other) => same(file, other))) chosen.push(file);
  }
  // Emptied so that a file taken back can be picked again.
  fileInput.value = '';
  syncFiles();
  syncLanguages();
});
syncFiles();
syncLanguages();

// A reload empties the form, and a pull of the finger is enough on a phone.
window.addEventListener('beforeunload', (ev) => {
  if (!untouched() && document.getElementById('result').classList.contains('hidden')) ev.preventDefault();
});

expire.addEventListener('change', syncExpiry);
syncExpiry();

const readsCustom = document.getElementById('reads-custom');
function syncReads() {
  const custom = reads.value === 'custom';
  document.getElementById('reads-help').classList.toggle('hidden', reads.value === '');
  document.getElementById('reads-custom-field').classList.toggle('hidden', !custom);
  readsCustom.disabled = !custom;
}

/** How many times the secret may be read, or null for no limit. */
function chosenReads() {
  if (reads.value === '') return null;
  return Number(reads.value === 'custom' ? readsCustom.value : reads.value);
}
reads.addEventListener('change', syncReads);
syncReads();

const password = document.getElementById('password');

// The page shown while files are on their way, in place of the form.
const bar = document.getElementById('sending-bar');

function startSending() {
  setText('sending-step', t('encrypting'));
  // Without a value, the bar moves without saying how far it is.
  bar.removeAttribute('value');
  createForm.classList.add('hidden');
  show('sending');
  document.getElementById('sending').focus();
}

function sent(share) {
  const percent = Math.floor(share * 100);
  if (percent < 100) bar.value = percent;
  // All of it has left: the server still has to put it away.
  else bar.removeAttribute('value');
  // By tens: it is read aloud every time it changes.
  const step = percent < 100 ? t('sending', { percent: percent - (percent % 10) }) : t('storing');
  if (document.getElementById('sending-step').textContent !== step) setText('sending-step', step);
}

/** Draws the link for a phone held next to this screen. */
function drawCode(link) {
  const modules = qrModules(link);
  const fold = document.getElementById('qr');
  fold.open = false;
  fold.classList.toggle('hidden', modules === null);
  if (modules === null) return;
  // Readers need the four empty modules all around.
  const side = modules.length + 8;
  document.getElementById('qr-image').setAttribute('viewBox', `0 0 ${side} ${side}`);
  document.getElementById('qr-modules').setAttribute('d', modules.flatMap((row, y) => (
    row.map((dark, x) => (dark ? `M${x + 4} ${y + 4}h1v1h-1z` : ''))
  )).join(''));
}

// What is being sent, kept until its links are shown. When the answer is lost, the
// secret may well exist: sending the very same request gets its links, where
// encrypting again would create another.
let attempt = null;

/** @param limits what goes with the payload in the request */
async function prepare(limits) {
  const text = secret.value;
  const files = [...chosen];
  const typed = password.value;
  const asked = JSON.stringify([text, typed, limits]);
  if (attempt?.asked === asked && attempt.files.length === files.length
    && files.every((file, rank) => file === attempt.files[rank])) return attempt;
  attempt = null;
  const content = { text, files: await readFiles() };
  if (requestSize(content) > maxSize) throw new Error(tooLarge());
  const { urlKey, payload } = await seal(content, typed);
  const key = b64encode(crypto.getRandomValues(new Uint8Array(16)));
  attempt = { asked, files, urlKey, password: typed, body: JSON.stringify({ idempotency_key: key, link_proof: await linkProof(urlKey), payload, ...limits }) };
  return attempt;
}

async function send(body) {
  const once = () => upload('api.php', {
    'Content-Type': 'application/json',
    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content,
  }, body, sent);
  try {
    return await once();
  } catch (err) {
    if (err.code !== 'network') throw err;
    // Most often a line that drops for a moment.
    await new Promise((resolve) => { setTimeout(resolve, 1500); });
    return once();
  }
}

createForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  hide('create-error');
  if (syncFiles() !== '') {
    fileAdd.focus();
    return;
  }
  const btn = document.getElementById('submit-btn');
  const label = btn.textContent;
  btn.disabled = true;
  btn.textContent = t('encrypting');
  // A text leaves at once; files may take minutes.
  if (chosen.length > 0) startSending();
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
      if (expiresAt * 1000 > latest()) {
        throw new Error(t('late_expiry', {
          date: latest().toLocaleString(document.documentElement.lang, { dateStyle: 'long', timeStyle: 'short' }),
        }));
      }
    }

    if (!canDecrypt()) throw new Error(t('insecure_context'));

    const { urlKey, body, password: used } = await prepare({
      expire: expire.value,
      expires_at: expiresAt,
      max_reads: chosenReads(),
    });
    const data = await send(body);
    attempt = null;

    const base = new URL('view.php', window.location.href);
    const link = base.href + '?id=' + data.id + '#' + urlKey;
    document.getElementById('share-link').value = link;
    drawCode(link);
    // The reader needs it too. The one that encrypted, whatever the field holds now.
    document.getElementById('password-result').classList.toggle('hidden', used === '');
    fill(document.getElementById('password-used'), used, false);
    document.getElementById('delete-link').value =
      new URL('delete.php', window.location.href).href +
      '?id=' + data.id + '#' + data.delete_token;

    hide('sending');
    createForm.classList.add('hidden');
    show('result');
    // What was being used is gone from the page: without this the keyboard
    // starts over from the top, and a screen reader says nothing.
    document.getElementById('created').focus();
  } catch (err) {
    if (err.code === 'key_reused') attempt = null;
    const expired = err.code === 'unauthorized' || err.code === 'bad_csrf';
    setText('create-error', expired ? t('session_expired') : t('create_failed', { error: err.message }));
    show('create-error');
    if (!document.getElementById('sending').classList.contains('hidden')) {
      hide('sending');
      createForm.classList.remove('hidden');
      btn.disabled = false;
      btn.focus();
    }
  } finally {
    btn.disabled = false;
    btn.textContent = label;
  }
});

document.getElementById('submit-btn').disabled = false;

document.getElementById('new-paste').addEventListener('click', () => {
  secret.value = '';
  chosen = [];
  syncFiles();
  syncLanguages();
  clearPassword();
  reads.value = [...reads.options].find((option) => option.defaultSelected).value;
  readsCustom.value = '';
  syncReads();
  syncExpiry();
  hide('result');
  createForm.classList.remove('hidden');
  secret.focus();
});
