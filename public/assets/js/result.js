// What the sender is given once the secret exists.
import { hide, show } from './dom.js';
import { fill } from './password.js';
import { qrModules } from './qr.js';

/** Draws the link for a phone held next to this screen. */
function drawCode(link) {
  const fold = document.getElementById('qr');
  fold.open = false;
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

/** @param password the one that encrypted, or '' */
export function showResult({ id, urlKey, deleteToken, password }) {
  const at = (page, rest) => `${new URL(page, window.location.href).href}?id=${id}#${rest}`;
  const link = at('view.php', urlKey);
  document.getElementById('share-link').value = link;
  document.getElementById('password-result').classList.toggle('hidden', password === '');
  fill(document.getElementById('password-used'), password, false);
  document.getElementById('delete-link').value = at('delete.php', deleteToken);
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
