// The titles a creator gives their secrets, kept in this browser and nowhere
// else: a title says what a secret is about, which the server must not learn.
// Nothing here may ever go into a request.
//
// One entry per secret rather than one list, so that two tabs do not overwrite
// each other. The path and the account are part of the name: several instances
// can share an origin, and several people a browser.

const prefix = (owner) => `stashbin:title:${new URL('.', window.location.href).pathname}:${owner}:`;

/** Whether the browser kept it: storage can be full, or refused altogether. */
export function saveTitle(owner, id, title) {
  try {
    localStorage.setItem(prefix(owner) + id, title);
    return true;
  } catch {
    return false;
  }
}

export function titleOf(owner, id) {
  try {
    return localStorage.getItem(prefix(owner) + id);
  } catch {
    return null;
  }
}

export function forgetTitle(owner, id) {
  try {
    localStorage.removeItem(prefix(owner) + id);
  } catch { /* Nothing could be stored either. */ }
}

/** Forgets the titles of every secret that is not among these. */
export function keepTitles(owner, ids) {
  try {
    const mine = prefix(owner);
    for (const key of Object.keys(localStorage)) {
      if (key.startsWith(mine) && !ids.includes(key.slice(mine.length))) localStorage.removeItem(key);
    }
  } catch { /* As above. */ }
}
