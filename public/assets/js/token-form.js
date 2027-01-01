// Forms whose token travels after the "#" of the link, where only a script can
// read it: deletion and invitation. Each names, in data-hash-token, what to say
// when the link has lost it.
import { t } from './i18n.js';
import './languages.js';
import './theme.js';
import './arrived.js';

const form = document.querySelector('form[data-hash-token]');

function refuse(why) {
  const error = form.querySelector('[data-hash-error]');
  error.textContent = why;
  error.classList.remove('hidden');
}

/** Whether the link still opens something, before anybody fills the form. Without an
 *  answer the form stays as it is: sending it tells as much. */
async function check(token) {
  const body = new URLSearchParams({ csrf: form.elements.csrf.value, token });
  const answer = await fetch(form.dataset.check, { method: 'POST', body }).then((res) => res.json()).catch(() => null);
  if (answer?.refused) {
    form.querySelector('button').disabled = true;
    refuse(answer.refused);
  } else if (answer?.username) {
    form.elements.username.value = answer.username;
    document.getElementById('invited').textContent = answer.says;
    document.getElementById('invited').classList.remove('hidden');
  }
}

if (form) {
  // Another link pasted over this one, which the browser does not load by itself.
  window.addEventListener('hashchange', () => window.location.reload());
  // Without the full stop or the bracket a sentence left behind the link.
  const [token] = window.location.hash.slice(1).match(/^[\w-]*/);
  if (token) {
    form.elements.token.value = token;
    form.querySelector('button').disabled = false;
    if (form.dataset.check) check(token);
  } else {
    refuse(t(form.dataset.hashToken));
  }
}
