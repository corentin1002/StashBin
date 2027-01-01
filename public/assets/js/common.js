// What several pages share: copy buttons, passwords that can be shown, dates in
// the reader's own timezone.
import { t } from './i18n.js';
import './languages.js';
import './theme.js';

// The button answers in place of its own label, which is why it is announced.
for (const btn of document.querySelectorAll('button.copy')) btn.setAttribute('aria-live', 'polite');

// Kept once: a second press must not take the answer for the label.
function answer(btn, key) {
  btn.dataset.label ??= btn.textContent;
  btn.textContent = t(key);
  clearTimeout(btn.restoring);
  btn.restoring = setTimeout(() => { btn.textContent = btn.dataset.label; }, key === 'copied' ? 1500 : 4000);
}

// Refused by the browser: the text is left selected, ready to be copied.
function leaveSelected(el) {
  // No browser copies from a field that hides what it holds.
  if (el.type === 'password') document.querySelector(`button.reveal[data-reveal="${el.id}"]`)?.click();
  getSelection().selectAllChildren(el);
  if (el.tagName === 'INPUT') el.select();
}

document.addEventListener('click', async (ev) => {
  const btn = ev.target.closest('button.copy');
  if (!btn) return;
  const el = document.getElementById(btn.dataset.copy);
  try {
    await navigator.clipboard.writeText(el.tagName === 'INPUT' ? el.value : el.textContent);
    answer(btn, 'copied');
    el.dispatchEvent(new Event('taken'));
  } catch {
    leaveSelected(el);
    answer(btn, 'copy_failed');
  }
});

// Hands a link to an application, through the system's own menu. Offered where
// there is one: phones and tablets, and some computers.
for (const btn of navigator.share ? document.querySelectorAll('button.share') : []) {
  btn.setAttribute('aria-live', 'polite');
  btn.classList.remove('hidden');
  btn.addEventListener('click', async () => {
    const el = document.getElementById(btn.dataset.share);
    try {
      await navigator.share({ url: el.value });
      el.dispatchEvent(new Event('taken'));
    } catch (err) {
      // Closing the menu without choosing is not a failure.
      if (err.name === 'AbortError') return;
      leaveSelected(el);
      answer(btn, 'copy_failed');
    }
  });
}

// Shows what a password field holds, so that what guards the secret can be
// read back before it is set for good. The field's own type carries the state:
// nothing else has to remember it. The button shows no word to swap — the
// stylesheet picks its glyph from aria-pressed — so only the name it is
// announced and hovered by is rewritten here.
export function nameReveal(btn, shown) {
  const label = shown ? t('hide_password') : t('show_password');
  btn.setAttribute('aria-pressed', String(shown));
  btn.setAttribute('aria-label', label);
  btn.title = label;
}

document.addEventListener('click', (ev) => {
  const btn = ev.target.closest('button.reveal');
  if (!btn) return;
  const field = document.getElementById(btn.dataset.reveal);
  const shown = field.type === 'text';
  field.type = shown ? 'password' : 'text';
  nameReveal(btn, !shown);
});

// --- Dates ------------------------------------------------------------------

// Instants are stored and served in UTC, because the server has no way of
// knowing where the reader is. The browser does, so it rewrites them here, in
// the language the page is already being served in. Without this script the
// dates stay readable — the element's own text is the UTC rendering, and says
// so.
for (const el of document.querySelectorAll('time[data-stamp]')) {
  const at = new Date(Number(el.dataset.stamp) * 1000);
  if (Number.isNaN(at.getTime())) continue;
  el.textContent = at.toLocaleString(document.documentElement.lang || undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
}

// The menus open without a script; closing them by going elsewhere takes one.
for (const menu of document.querySelectorAll('details.menu')) {
  document.addEventListener('click', (ev) => {
    if (!menu.contains(ev.target)) menu.open = false;
  });
  document.addEventListener('keydown', (ev) => {
    if (ev.key !== 'Escape' || !menu.open) return;
    menu.open = false;
    menu.querySelector('summary').focus();
  });
  // Left with the keyboard, it would hide what comes next.
  menu.addEventListener('focusout', (ev) => {
    if (ev.relatedTarget && !menu.contains(ev.relatedTarget)) menu.open = false;
  });
}

// Some browsers let a page offer its own installation. Elsewhere the about page
// says which of the browser's menus does it.
window.addEventListener('beforeinstallprompt', (offer) => {
  const buttons = document.querySelectorAll('[data-install]');
  // Without a button of ours, the browser's own offer is left alone.
  if (buttons.length === 0) return;
  offer.preventDefault();
  for (const button of buttons) {
    button.classList.remove('hidden');
    // An offer serves once: if it is declined, the browser sends another.
    button.onclick = () => {
      buttons.forEach((el) => el.classList.add('hidden'));
      offer.prompt();
    };
  }
});

// Recent browsers open and close a dialog from the markup alone; this does it
// for the others.
if (!('command' in HTMLButtonElement.prototype)) {
  document.addEventListener('click', (ev) => {
    const btn = ev.target.closest('button[commandfor]');
    if (!btn) return;
    const dialog = document.getElementById(btn.getAttribute('commandfor'));
    if (btn.getAttribute('command') === 'show-modal') dialog.showModal();
    else dialog.close();
  });
}
