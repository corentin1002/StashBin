// What the sender is given once the secret exists.
import { hide, setText, show } from './dom.js';
import { t } from './i18n.js';
import { fill } from './password.js';
import { qrModules } from './qr.js';

const shareLink = document.getElementById('share-link');
const qr = document.getElementById('qr');

/** Draws the link for a phone held next to this screen. */
function drawCode(link) {
  qr.open = false;
  hide('qr');
  const modules = qrModules(link);
  if (modules === null) return;
  show('qr');
  // Readers need the four empty modules all around.
  const side = modules.length + 8;
  document.getElementById('qr-image').setAttribute('viewBox', `0 0 ${side} ${side}`);
  document.getElementById('qr-modules').setAttribute('d', modules.flatMap((row, y) => (
    row.map((dark, x) => (dark ? `M${x + 4} ${y + 4}h1v1h-1z` : ''))
  )).join(''));
}

let taken = true;

/** Whether the link, shown once, can be lost: nobody has copied it, handed it over or
 *  shown its code yet. */
export const linkAtRisk = () => !taken;

// "taken" comes from the buttons of common.js; "copy" from the keyboard or a menu.
for (const way of ['taken', 'copy']) shareLink.addEventListener(way, () => { taken = true; });
qr.addEventListener('toggle', () => { if (qr.open) taken = true; });

function limitsOf(expires, reads) {
  const until = expires === null ? t('result_forever') : t('result_expires', {
    date: new Date(expires * 1000).toLocaleString(document.documentElement.lang, { dateStyle: 'long', timeStyle: 'short' }),
  });
  if (reads === null) return `${until} ${t('result_unlimited')}`;
  return `${until} ${reads === 1 ? t('result_once') : t('result_reads', { count: reads })}`;
}

/** @param made what the API answered
 *  @param password the one that encrypted, or '' */
export function showResult(made, urlKey, password) {
  const at = (page, rest) => `${new URL(page, window.location.href).href}?id=${made.id}#${rest}`;
  const link = at('view.php', urlKey);
  shareLink.value = link;
  taken = false;
  setText('result-limits', limitsOf(made.expires, made.max_reads));
  document.getElementById('password-result').classList.toggle('hidden', password === '');
  fill(document.getElementById('password-used'), password, false);
  const deletion = document.getElementById('delete-link');
  if (deletion) deletion.value = at('delete.php', made.delete_token);
  hide('sending');
  hide('create-form');
  show('result');
  // What was being used is gone from the page: without this the keyboard
  // starts over from the top, and a screen reader says nothing.
  document.getElementById('created').focus();
  // Last: whatever goes wrong here, the link is there.
  try {
    drawCode(link);
  } catch (err) {
    console.error(err);
  }
}

export function forgetLink() {
  taken = true;
  shareLink.value = '';
  fill(document.getElementById('password-used'), '', false);
}
