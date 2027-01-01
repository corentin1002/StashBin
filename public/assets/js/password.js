// The password field of the creation page, and the passwords it makes up.
import { nameReveal } from './common.js';

const field = document.getElementById('password');
const options = document.getElementById('password-options');
const length = document.getElementById('password-length');
const kinds = [...options.querySelectorAll('input[data-kind]')];

// Without what is mistaken for something else when read aloud or copied by hand:
// i, l, o, 0 and 1. Nor the symbols a command line or a web address would take for
// its own.
const LETTERS = 'abcdefghjkmnpqrstuvwxyz';
const MORE = { capitals: 'ABCDEFGHJKMNPQRSTUVWXYZ', digits: '23456789', symbols: '*+-=?@_:' };

/** As many characters, with at least one of each kind asked for. */
export function newPassword(size = 20, wanted = ['capitals', 'digits']) {
  const sets = [LETTERS, ...wanted.map((kind) => MORE[kind])];
  const all = sets.join('');
  for (;;) {
    let made = '';
    while (made.length < size) {
      const [byte] = crypto.getRandomValues(new Uint8Array(1));
      // The bytes past the last full turn would favour the first characters.
      if (byte < 256 - (256 % all.length)) made += all[byte % all.length];
    }
    // Drawn again whole: putting the missing one in would make some places, or some
    // characters, likelier than others.
    if (sets.every((set) => [...made].some((c) => set.includes(c)))) return made;
  }
}

let generated = null;

/** The choices go with a password made up here: one that somebody typed is theirs. */
function sync() {
  options.classList.toggle('hidden', madeUp() === null);
  document.getElementById('password-copy').classList.toggle('hidden', field.value === '');
}

/** Puts a password in a field, in the clear or behind its eye. */
export function fill(input, value, shown) {
  input.value = value;
  input.type = shown ? 'text' : 'password';
  nameReveal(document.querySelector(`button.reveal[data-reveal="${input.id}"]`), shown);
}

function set(value, shown) {
  fill(field, value, shown);
  sync();
}

function makeUp() {
  options.querySelector('output').value = length.value;
  generated = newPassword(Number(length.value), kinds.filter((box) => box.checked).map((box) => box.dataset.kind));
  // Shown: nobody else knows it yet, its author included.
  set(generated, true);
}

document.getElementById('password-new').addEventListener('click', makeUp);
options.addEventListener('input', makeUp);
field.addEventListener('input', sync);

/** What the page made up and nobody changed since, or null. */
const madeUp = () => (generated !== null && field.value === generated ? generated : null);

/** Emptied and hidden again: the next password starts under the same protection as
 *  the first, whatever the previous one was revealed as. */
export function clearPassword() {
  generated = null;
  set('', false);
}
