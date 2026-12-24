// The page's strings, in the language it was served in.

// The strings come from the page, where PHP put them: the CSP forbids inline
// script, and a client-owned dictionary would end up diverging from the
// server's. The empty object covers pages that publish none.
const STRINGS = JSON.parse(document.body.dataset.i18n || '{}');

export function t(key, vars) {
  let s = STRINGS[key] !== undefined ? STRINGS[key] : key;
  for (const name in vars) s = s.split('{' + name + '}').join(vars[name]);
  return s;
}

// An API error. The code is the stable contract; the message is translated and
// serves display only.
export function apiError(data) {
  const err = new Error(data.error || t('server_error'));
  err.code = data.code;
  return err;
}
