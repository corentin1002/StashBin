'use strict';

// --- Translations -----------------------------------------------------------

// The strings come from the page, where PHP put them: the CSP forbids inline
// script, and a client-owned dictionary would end up diverging from the
// server's. The empty object covers pages that publish none.
const STRINGS = JSON.parse(document.body.dataset.i18n || '{}');

function t(key, vars) {
  let s = STRINGS[key] !== undefined ? STRINGS[key] : key;
  for (const name in vars) s = s.split('{' + name + '}').join(vars[name]);
  return s;
}

// An API error. The code is the stable contract; the message is translated and
// serves display only.
function apiError(data) {
  const err = new Error(data.error || t('server_error'));
  err.code = data.code;
  return err;
}

// --- Utilities --------------------------------------------------------------

// What OWASP recommends for PBKDF2-SHA256. Written into each payload, so that
// raising it never makes an older secret unreadable.
const PBKDF2_ITERATIONS = 600000;

function b64encode(buf) {
  const bytes = new Uint8Array(buf);
  let binary = '';
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
  }
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function b64decode(str) {
  const binary = atob(str.replace(/-/g, '+').replace(/_/g, '/'));
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

// 32 bytes in base64url, without padding: what encryptText() puts in a link.
// A key cut short by a chat application, or carrying the full stop that ended
// the sentence, decrypts nothing — and has to be recognised before a single-use
// secret is fetched, since fetching is what destroys it.
function isLinkKey(str) {
  return /^[A-Za-z0-9_-]{43}$/.test(str);
}

// Absent outside a secure context: over plain HTTP the browser offers no
// cryptography at all.
function canDecrypt() {
  return Boolean(globalThis.crypto && crypto.subtle);
}

// Derives the AES key from the URL key and the optional password. The server
// sees neither.
async function deriveKey(urlKeyBytes, password, salt, iterations) {
  const passwordBytes = new TextEncoder().encode(password || '');
  const material = new Uint8Array(urlKeyBytes.length + passwordBytes.length);
  material.set(urlKeyBytes);
  material.set(passwordBytes, urlKeyBytes.length);
  const base = await crypto.subtle.importKey('raw', material, 'PBKDF2', false, ['deriveKey']);
  return crypto.subtle.deriveKey(
    { name: 'PBKDF2', salt, iterations, hash: 'SHA-256' },
    base,
    { name: 'AES-GCM', length: 256 },
    false,
    ['encrypt', 'decrypt']
  );
}

async function encryptText(text, password) {
  const urlKey = crypto.getRandomValues(new Uint8Array(32));
  const salt = crypto.getRandomValues(new Uint8Array(16));
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const key = await deriveKey(urlKey, password, salt, PBKDF2_ITERATIONS);
  const ct = await crypto.subtle.encrypt(
    { name: 'AES-GCM', iv },
    key,
    new TextEncoder().encode(text)
  );
  return {
    urlKey: b64encode(urlKey),
    payload: {
      v: 1,
      iv: b64encode(iv),
      salt: b64encode(salt),
      iter: PBKDF2_ITERATIONS,
      pwd: password ? 1 : 0,
      ct: b64encode(ct),
    },
  };
}

async function decryptPayload(payload, urlKeyStr, password) {
  const key = await deriveKey(
    b64decode(urlKeyStr),
    password,
    b64decode(payload.salt),
    payload.iter
  );
  const plain = await crypto.subtle.decrypt(
    { name: 'AES-GCM', iv: b64decode(payload.iv) },
    key,
    b64decode(payload.ct)
  );
  return new TextDecoder().decode(plain);
}

function show(id) { document.getElementById(id).classList.remove('hidden'); }
function hide(id) { document.getElementById(id).classList.add('hidden'); }
function setText(id, text) { document.getElementById(id).textContent = text; }

document.addEventListener('click', (ev) => {
  const btn = ev.target.closest('button.copy');
  if (!btn) return;
  const el = document.getElementById(btn.dataset.copy);
  const text = el.tagName === 'INPUT' ? el.value : el.textContent;
  navigator.clipboard.writeText(text).then(() => {
    const old = btn.textContent;
    btn.textContent = t('copied');
    setTimeout(() => { btn.textContent = old; }, 1500);
  });
});

// Shows what a password field holds, so that what guards the secret can be
// read back before it is set for good. The field's own type carries the state:
// nothing else has to remember it. The button shows no word to swap — the
// stylesheet picks its glyph from aria-pressed — so only the name it is
// announced and hovered by is rewritten here.
function nameReveal(btn, shown) {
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

// --- Creation page ----------------------------------------------------------

const createForm = document.getElementById('create-form');
if (createForm) {
  const expire = document.getElementById('expire');
  const expireAtField = document.getElementById('expire-at-field');
  const expireDate = document.getElementById('expire-date');
  const expireTime = document.getElementById('expire-time');

  const pad = (n) => String(n).padStart(2, '0');
  const dateValue = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const timeValue = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;

  /** The instant the two fields denote, in seconds, or NaN if either is empty. */
  function chosenInstant() {
    if (!expireDate.value || !expireTime.value) return NaN;
    return Math.floor(new Date(`${expireDate.value}T${expireTime.value}`).getTime() / 1000);
  }

  /** Now, rounded up to the next whole minute — the fields have no seconds. */
  function nextMinute() {
    const d = new Date(Date.now() + 60000);
    d.setSeconds(0, 0);
    return d;
  }

  function syncExpiry() {
    const custom = expire.value === 'custom';
    expireAtField.classList.toggle('hidden', !custom);
    expireDate.required = custom;
    expireTime.required = custom;
    if (!custom) return;
    // Filled with the time it is, so that only what matters has to be changed,
    // and refreshed whenever the fields are empty or already behind the clock:
    // a form left open for an hour must not offer an instant already past.
    const soon = nextMinute();
    if (!(chosenInstant() > Date.now() / 1000)) {
      expireDate.value = dateValue(soon);
      expireTime.value = timeValue(soon);
    }
    expireDate.min = dateValue(soon);
  }

  expire.addEventListener('change', syncExpiry);
  syncExpiry();

  createForm.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    hide('create-error');
    const btn = document.getElementById('submit-btn');
    const label = btn.textContent;
    btn.disabled = true;
    btn.textContent = t('encrypting');
    try {
      // The instant is read before anything is encrypted: a date already past
      // is the visitor's mistake to fix, not work to throw away afterwards.
      let expiresAt = null;
      if (expire.value === 'custom') {
        expiresAt = chosenInstant();
        if (!Number.isFinite(expiresAt) || expiresAt * 1000 <= Date.now()) {
          // Put the fields back on a usable instant rather than leave the
          // visitor to work out which of the two is at fault.
          syncExpiry();
          throw new Error(t('bad_expiry'));
        }
      }

      if (!canDecrypt()) throw new Error(t('insecure_context'));

      const text = document.getElementById('secret').value;
      const password = document.getElementById('password').value;
      const { urlKey, payload } = await encryptText(text, password);

      const res = await fetch('api.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content,
        },
        body: JSON.stringify({
          payload,
          expire: expire.value,
          expires_at: expiresAt,
          burn: document.getElementById('burn').checked,
        }),
      });
      const data = await res.json();
      if (!res.ok) throw apiError(data);

      const base = new URL('view.php', window.location.href);
      document.getElementById('share-link').value =
        base.href + '?id=' + data.id + '#' + urlKey;
      document.getElementById('delete-link').value =
        new URL('delete.php', window.location.href).href +
        '?id=' + data.id + '#' + data.delete_token;

      createForm.classList.add('hidden');
      show('result');
    } catch (err) {
      setText('create-error', t('create_failed', { error: err.message }));
      show('create-error');
    } finally {
      btn.disabled = false;
      btn.textContent = label;
    }
  });

  document.getElementById('new-paste').addEventListener('click', () => {
    document.getElementById('secret').value = '';
    // Emptied and hidden again: the next password starts under the same
    // protection as the first, whatever the previous one was revealed as.
    const password = document.getElementById('password');
    password.value = '';
    password.type = 'password';
    nameReveal(document.querySelector('button.reveal[data-reveal="password"]'), false);
    document.getElementById('burn').checked = false;
    syncExpiry();
    hide('result');
    createForm.classList.remove('hidden');
  });
}

// --- Deletion page ----------------------------------------------------------

const deleteForm = document.getElementById('delete-form');
if (deleteForm) {
  const token = decodeURIComponent(window.location.hash.slice(1));
  if (token) {
    document.getElementById('delete-token').value = token;
    document.getElementById('delete-btn').disabled = false;
  } else {
    setText('delete-error', t('missing_token'));
    show('delete-error');
  }
}

// --- Reading page -----------------------------------------------------------

const statusEl = document.getElementById('status');
if (statusEl && !createForm) {
  const params = new URLSearchParams(window.location.search);
  const id = params.get('id');
  const urlKey = window.location.hash.slice(1);

  async function fetchAndDecrypt() {
    setText('status', t('decrypting'));
    show('status');
    const res = await fetch('api.php?id=' + encodeURIComponent(id));
    const data = await res.json();
    if (!res.ok) throw apiError(data);
    const payload = data.payload;

    const tryDecrypt = async (password) => {
      const text = await decryptPayload(payload, urlKey, password);
      hide('status');
      hide('password-prompt');
      setText('secret-text', text);
      if (data.burn) show('burned-notice');
      show('content');
    };

    if (payload.pwd) {
      hide('status');
      show('password-prompt');
      document.getElementById('password-form').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        hide('decrypt-error');
        try {
          await tryDecrypt(document.getElementById('paste-password').value);
        } catch {
          setText('decrypt-error', t('bad_password'));
          show('decrypt-error');
        }
      });
      if (data.burn) {
        setText('status', t('burn_already_fetched'));
        show('status');
      }
    } else {
      await tryDecrypt('');
    }
  }

  (async () => {
    // Said here rather than in the HTML: without this script there is nothing
    // to wait for, and a page that says "Loading…" for ever explains nothing.
    setText('status', t('loading'));
    if (!id || !urlKey) {
      setText('status', t('missing_key'));
      return;
    }
    // Both checks come before any request. Failing after the payload has been
    // fetched would destroy a single-use secret nobody got to read.
    if (!isLinkKey(urlKey)) {
      setText('status', t('damaged_key'));
      return;
    }
    if (!canDecrypt()) {
      setText('status', t('insecure_context'));
      return;
    }
    try {
      const metaRes = await fetch('api.php?id=' + encodeURIComponent(id) + '&meta=1');
      const meta = await metaRes.json();
      if (!metaRes.ok) throw apiError(meta);

      if (meta.burn) {
        hide('status');
        show('burn-confirm');
        document.getElementById('reveal-btn').addEventListener('click', () => {
          hide('burn-confirm');
          fetchAndDecrypt().catch(showError);
        }, { once: true });
      } else {
        await fetchAndDecrypt();
      }
    } catch (err) {
      showError(err);
    }
  })();

  function showError(err) {
    hide('password-prompt');
    setText('status',
      err.code === 'not_found'
        ? t('not_found')
        : t('error', { error: err.message }));
    show('status');
  }
}
