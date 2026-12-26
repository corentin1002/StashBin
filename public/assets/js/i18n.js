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

// Asks the API. An error carries a code, which is the stable contract, and a
// translated message, which serves display only. "network" is ours: no answer, or
// one that is not the API's, whose message would be the browser's own, in English.
export async function request(url, options) {
  let data;
  try {
    const res = await fetch(url, options);
    data = await res.json();
    if (res.ok) return data;
    if (!data.code) throw new Error('not an answer of the API');
  } catch {
    data = { code: 'network', error: t('network_error') };
  }
  throw Object.assign(new Error(data.error), { code: data.code });
}
