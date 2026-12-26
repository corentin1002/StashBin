// Forms whose token travels after the "#" of the link, where only a script can
// read it: deletion and invitation. Each names, in data-hash-token, what to say
// when the link has lost it.
import { t } from './i18n.js';
import './languages.js';

const form = document.querySelector('form[data-hash-token]');
if (form) {
  const token = decodeURIComponent(window.location.hash.slice(1));
  if (token) {
    form.elements.token.value = token;
    form.querySelector('button').disabled = false;
  } else {
    const error = form.querySelector('[data-hash-error]');
    error.textContent = t(form.dataset.hashToken);
    error.classList.remove('hidden');
  }
}
