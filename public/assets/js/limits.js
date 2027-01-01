// How long a new secret lasts, and how many times it can be read.
import { t } from './i18n.js';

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

// The longest a secret may last here, in seconds, or NaN when nothing says so.
const longest = Number(expire.dataset.longest ?? NaN);
const latest = () => new Date(Date.now() + longest * 1000);

/** Tomorrow at this time, or the longest allowed when that is sooner. Sent without
 *  changing anything, the secret must outlive the time it takes to be opened. */
function tomorrow() {
  const d = new Date(Date.now() + 1000 * Math.min(longest || Infinity, 86400));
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
  // Refreshed whenever the fields are empty or already behind the clock: a form left
  // open must not offer an instant already past.
  if (!(chosenInstant() > Date.now() / 1000)) {
    expireDate.value = dateValue(tomorrow());
    expireTime.value = timeValue(tomorrow());
  }
  expireDate.min = dateValue(new Date());
  if (longest) expireDate.max = dateValue(latest());
}

/** The instant asked for, in seconds, or null for one of the lifetimes on offer. */
function expiresAt() {
  if (expire.value !== 'custom') return null;
  const at = chosenInstant();
  if (!Number.isFinite(at) || at * 1000 <= Date.now()) {
    // Put the fields back on a usable instant rather than leave the visitor to
    // work out which of the two is at fault.
    syncExpiry();
    throw new Error(t('bad_expiry'));
  }
  if (at * 1000 > latest()) {
    throw new Error(t('late_expiry', {
      date: latest().toLocaleString(document.documentElement.lang, { dateStyle: 'long', timeStyle: 'short' }),
    }));
  }
  return at;
}

expire.addEventListener('change', syncExpiry);
syncExpiry();

const reads = document.getElementById('reads');
const readsCustom = document.getElementById('reads-custom');
function syncReads() {
  const custom = reads.value === 'custom';
  document.getElementById('reads-help').classList.toggle('hidden', reads.value === '');
  document.getElementById('reads-open').classList.toggle('hidden', reads.value !== '');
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

/** As the API takes them. Throws what the visitor has to be told. */
export const limits = () => ({ expire: expire.value, expires_at: expiresAt(), max_reads: chosenReads() });

export function resetLimits() {
  expire.value = [...expire.options].find((option) => option.defaultSelected).value;
  reads.value = [...reads.options].find((option) => option.defaultSelected).value;
  readsCustom.value = '';
  syncReads();
  syncExpiry();
}
