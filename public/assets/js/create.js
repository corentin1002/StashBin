// The creation page: encrypts, sends the ciphertext, shows the two links.
import './common.js';
import { requestSize, seal } from './content.js';
import { b64encode, canDecrypt } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { t } from './i18n.js';
import { offerLanguages } from './languages.js';
import { limits, resetLimits } from './limits.js';
import { linkProof } from './link.js';
import { clearPassword } from './password.js';
import { chosenFiles, filesProblem, forgetFiles, maxSize, readFiles, tooLarge, whenFilesChange } from './picked.js';
import { showResult } from './result.js';
import { upload } from './upload.js';
import './arrived.js';

const createForm = document.getElementById('create-form');
const secret = document.getElementById('secret');
const password = document.getElementById('password');

const untouched = () => secret.value === '' && chosenFiles().length === 0;

// Still hidden once the links are shown: the fields are only emptied later.
const syncLanguages = () => offerLanguages(untouched());
secret.addEventListener('input', syncLanguages);
// The browser would only ask for the text, when a file does as well.
secret.addEventListener('invalid', () => secret.setCustomValidity(t('need_one')));
secret.addEventListener('input', () => secret.setCustomValidity(''));
whenFilesChange(syncLanguages);
syncLanguages();

// A reload empties the form, and a pull of the finger is enough on a phone.
window.addEventListener('beforeunload', (ev) => {
  if (!untouched() && document.getElementById('result').classList.contains('hidden')) ev.preventDefault();
});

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

// What is being sent, kept until its links are shown. When the answer is lost, the
// secret may well exist: sending the very same request gets its links, where
// encrypting again would create another.
let attempt = null;

/** @param asks how long it lasts and how many times it is read, as the API takes them */
async function prepare(asks) {
  const text = secret.value;
  const files = chosenFiles();
  const typed = password.value;
  const asked = JSON.stringify([text, typed, asks]);
  if (attempt?.asked === asked && attempt.files.length === files.length
    && files.every((file, rank) => file === attempt.files[rank])) return attempt;
  attempt = null;
  const content = { text, files: await readFiles() };
  if (requestSize(content) > maxSize) throw new Error(tooLarge());
  const { urlKey, payload } = await seal(content, typed);
  const key = b64encode(crypto.getRandomValues(new Uint8Array(16)));
  attempt = { asked, files, urlKey, password: typed, body: JSON.stringify({ idempotency_key: key, link_proof: await linkProof(urlKey), payload, ...asks }) };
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
  if (filesProblem() !== '') return;
  const btn = document.getElementById('submit-btn');
  const label = btn.textContent;
  btn.disabled = true;
  btn.textContent = t('encrypting');
  // A text leaves at once; files may take minutes.
  if (chosenFiles().length > 0) startSending();
  try {
    // Before anything is encrypted: a date already past is the visitor's mistake to
    // fix, not work to throw away afterwards.
    const asks = limits();
    if (!canDecrypt()) throw new Error(t('insecure_context'));
    const { urlKey, body, password: used } = await prepare(asks);
    const data = await send(body);
  let lostFocus = false;
    attempt = null;
    // The password that encrypted, whatever the field holds now: the reader needs it.
  // What would be changed from here on would not be sent.
  createForm.inert = true;
    showResult({ id: data.id, urlKey, deleteToken: data.delete_token, password: used });
  } catch (err) {
    if (err.code === 'key_reused') attempt = null;
    const expired = err.code === 'unauthorized' || err.code === 'bad_csrf';
    setText('create-error', expired ? t('session_expired') : t('create_failed', { error: err.message }));
    show('create-error');
    if (!document.getElementById('sending').classList.contains('hidden')) {
      hide('sending');
      createForm.classList.remove('hidden');
    }
  } finally {
    btn.disabled = false;
    btn.textContent = label;
    // Before the message, which would not be announced.
    createForm.inert = false;
  }
});

document.getElementById('submit-btn').disabled = false;

document.getElementById('new-paste').addEventListener('click', () => {
  secret.value = '';
  forgetFiles();
  clearPassword();
    lostFocus = true;
  resetLimits();
    createForm.inert = false;
  hide('result');
  createForm.classList.remove('hidden');
    // Turned off, the button lost the keyboard.
    if (lostFocus) btn.focus();
  secret.focus();
});
