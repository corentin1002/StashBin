// The language menu of the top bar.

const menu = document.getElementById('languages');

// What follows the "#" is the key of a secret, or a token: the server never sees
// it, so it cannot put it in the links itself.
for (const a of menu?.querySelectorAll('a') ?? []) a.hash = window.location.hash;

// Changing language loads the page again. It goes away while that would lose
// something: a secret being typed, or one that can only be read once.
export function offerLanguages(offered) {
  menu?.classList.toggle('hidden', !offered);
}
