// The creation page: encrypts, sends the ciphertext, shows the two links.
import { nameReveal } from './common.js';
import { canDecrypt, encryptText } from './crypto.js';
import { hide, setText, show } from './dom.js';
import { apiError, t } from './i18n.js';
import { saveTitle } from './titles.js';

const createForm = document.getElementById('create-form');
// Absent from an open instance, which has no list to show a title in.
const titleField = document.getElementById('title');
const expire = document.getElementById('expire');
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

/** Now, rounded up to the next whole minute — the fields have no seconds. */
function nextMinute() {
  const d = new Date(Date.now() + 60000);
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

expire.addEventListener('change', syncExpiry);
syncExpiry();

createForm.addEventListener('submit', async (ev) => {
  ev.preventDefault();
  hide('create-error');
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

    const text = document.getElementById('secret').value;
    const password = document.getElementById('password').value;
    const { urlKey, payload } = await encryptText(text, password);

    const res = await fetch('api.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content,
      },
      body: JSON.stringify({
        payload,
        expire: expire.value,
        expires_at: expiresAt,
        burn: document.getElementById('burn').checked,
      }),
    });
    const data = await res.json();
    if (!res.ok) throw apiError(data);

    const base = new URL('view.php', window.location.href);
    document.getElementById('share-link').value =
      base.href + '?id=' + data.id + '#' + urlKey;
    document.getElementById('delete-link').value =
      new URL('delete.php', window.location.href).href +
      '?id=' + data.id + '#' + data.delete_token;

    // The secret exists by now: a title that cannot be kept is no failure.
    const title = titleField?.value.trim();
    const lost = Boolean(title) && !saveTitle(createForm.dataset.owner, data.id, title);
    document.getElementById('title-lost').classList.toggle('hidden', !lost);

    createForm.classList.add('hidden');
    show('result');
    // What was being used is gone from the page: without this the keyboard
    // starts over from the top, and a screen reader says nothing.
    document.getElementById('created').focus();
  } catch (err) {
    setText('create-error', t('create_failed', { error: err.message }));
    show('create-error');
  } finally {
    btn.disabled = false;
    btn.textContent = label;
  }
});

document.getElementById('new-paste').addEventListener('click', () => {
  document.getElementById('secret').value = '';
  if (titleField) titleField.value = '';
  // Emptied and hidden again: the next password starts under the same
  // protection as the first, whatever the previous one was revealed as.
  const password = document.getElementById('password');
  password.value = '';
  password.type = 'password';
  nameReveal(document.querySelector('button.reveal[data-reveal="password"]'), false);
  document.getElementById('burn').checked = false;
  syncExpiry();
  hide('result');
  createForm.classList.remove('hidden');
  document.getElementById('secret').focus();
});
