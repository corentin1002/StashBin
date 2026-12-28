// assets/js/crypto.js, called directly: the heart of the product.
import { readFileSync } from 'node:fs';
import {
  assertEq,
  assertTrue,
  context,
  group,
  lab,
  page,
  test,
} from './setup.mjs';

group('Execution context');

await test('the page runs in a secure context', async () => {
  // Without it, crypto.subtle is absent and nothing can be encrypted: this is
  // the constraint that makes HTTPS mandatory in production, rather than a mere
  // piece of advice. This test also guards the ones after it: if the
  // application stopped being served from a secure origin, they would all fail
  // without the cause being legible.
  const state = await lab.evaluate(() => ({
    secure: window.isSecureContext,
    subtle: typeof crypto?.subtle?.importKey,
  }));
  assertTrue(state.secure, 'window.isSecureContext is true');
  assertEq('function', state.subtle, 'crypto.subtle.importKey available');
});

await test('the cryptography loads on its own, away from any page of the application', async () => {
  const defined = await lab.evaluate(() => ['b64encode', 'b64decode', 'deriveKey', 'encryptText', 'decryptPayload']
    .filter((n) => typeof globalThis[n] === 'function'));
  assertEq(5, defined.length, `five functions expected, found: ${defined.join(', ')}`);
});

// ---------------------------------------------------------------------------
group('Cryptography — round trip');

for (const [label, text] of [
  ['plain ASCII text', 'server password: hunter2'],
  ['accents and French punctuation', 'Aujourd’hui — château, œuf, ça va ?'],
  ['emoji and symbols', '🔐 key → vault 🗝️ ✔'],
  ['line breaks and tabs', 'line 1\n\tline 2\r\nline 3'],
  ['JSON control characters', 'quote " backslash \\ brace }'],
  ['long text (64 KiB)', 'A'.repeat(65536)],
  ['a single letter', 'x'],
]) {
  await test(`decrypts what was encrypted: ${label}`, async () => {
    const out = await lab.evaluate(async (t) => {
      const { urlKey, payload } = await encryptText(t, '');
      return decryptPayload(payload, urlKey, '');
    }, text);
    assertEq(text, out, 'text returned unchanged');
  });
}

await test('decrypts what clients/stash.php produces', async () => {
  // tests/api/encryption.php checks that the server produces this very vector.
  const vector = JSON.parse(readFileSync('/app/tests/vector.json', 'utf8'));
  const out = await lab.evaluate((v) => decryptPayload(v.payload, v.urlKey, v.password), vector);
  assertEq(vector.text, out, 'text returned unchanged');
});

await test('decrypts a password-protected secret', async () => {
  const out = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('guarded secret', 'pass phrase');
    return decryptPayload(payload, urlKey, 'pass phrase');
  });
  assertEq('guarded secret', out, 'correct password accepted');
});

// ---------------------------------------------------------------------------
group('Cryptography — a ciphertext will not be forced');

await test('a wrong password fails', async () => {
  const ok = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('secret', 'right phrase');
    try { await decryptPayload(payload, urlKey, 'wrong phrase'); return false; } catch { return true; }
  });
  assertTrue(ok, 'decryption refused');
});

await test('a wrong URL key fails', async () => {
  const ok = await lab.evaluate(async () => {
    const { payload } = await encryptText('secret', '');
    const other = await encryptText('other', '');
    try { await decryptPayload(payload, other.urlKey, ''); return false; } catch { return true; }
  });
  assertTrue(ok, 'decryption refused');
});

await test('a password supplied when there was none fails', async () => {
  const ok = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('secret', '');
    try { await decryptPayload(payload, urlKey, 'unexpected'); return false; } catch { return true; }
  });
  assertTrue(ok, 'derivation really does depend on the password');
});

await test('an altered ciphertext is rejected (AES-GCM authentication)', async () => {
  const ok = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('secret', '');
    const bytes = b64decode(payload.ct);
    bytes[Math.floor(bytes.length / 2)] ^= 0x01; // a single bit flipped
    payload.ct = b64encode(bytes);
    try { await decryptPayload(payload, urlKey, ''); return false; } catch { return true; }
  });
  assertTrue(ok, 'one changed bit is enough to invalidate the message');
});

await test('an altered initialisation vector is rejected', async () => {
  const ok = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('secret', '');
    const iv = b64decode(payload.iv);
    iv[0] ^= 0xff;
    payload.iv = b64encode(iv);
    try { await decryptPayload(payload, urlKey, ''); return false; } catch { return true; }
  });
  assertTrue(ok, 'the vector is part of the authentication');
});

await test('an altered salt is rejected', async () => {
  const ok = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('secret', '');
    const salt = b64decode(payload.salt);
    salt[0] ^= 0xff;
    payload.salt = b64encode(salt);
    try { await decryptPayload(payload, urlKey, ''); return false; } catch { return true; }
  });
  assertTrue(ok, 'the salt changes the derived key');
});

// ---------------------------------------------------------------------------
group('Cryptography — payload parameters');

await test('each encryption draws a fresh key, salt and vector', async () => {
  const r = await lab.evaluate(async () => {
    const a = await encryptText('same text', '');
    const b = await encryptText('same text', '');
    return {
      keys: a.urlKey !== b.urlKey,
      salts: a.payload.salt !== b.payload.salt,
      vectors: a.payload.iv !== b.payload.iv,
      ciphertexts: a.payload.ct !== b.payload.ct,
    };
  });
  assertTrue(r.keys, 'distinct URL keys');
  assertTrue(r.salts, 'distinct salts');
  assertTrue(r.vectors, 'distinct vectors');
  assertTrue(r.ciphertexts, 'the same text never produces the same ciphertext twice');
});

await test('the sizes match what the README announces', async () => {
  const r = await lab.evaluate(async () => {
    const { urlKey, payload } = await encryptText('x', '');
    return {
      urlKey: b64decode(urlKey).length,
      salt: b64decode(payload.salt).length,
      iv: b64decode(payload.iv).length,
      iter: payload.iter,
      v: payload.v,
    };
  });
  assertEq(32, r.urlKey, '256-bit URL key');
  assertEq(16, r.salt, '128-bit salt');
  assertEq(12, r.iv, '96-bit vector');
  assertEq(600000, r.iter, '600,000 PBKDF2 iterations');
  assertEq(1, r.v, 'format version');
});

await test('a secret encrypted with the former iteration count still opens', async () => {
  // The reader follows the payload, not the constant: raising the constant must
  // not lock anyone out of the links already handed out.
  const out = await lab.evaluate(async () => {
    const urlKey = crypto.getRandomValues(new Uint8Array(32));
    const salt = crypto.getRandomValues(new Uint8Array(16));
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const key = await deriveKey(urlKey, 'phrase', salt, 310000);
    const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, new TextEncoder().encode('older secret'));
    const payload = { v: 1, iv: b64encode(iv), salt: b64encode(salt), iter: 310000, pwd: 1, ct: b64encode(ct) };
    return decryptPayload(payload, b64encode(urlKey), 'phrase');
  });
  assertEq('older secret', out, 'decrypted with its own count');
});

await test('the "pwd" flag reflects whether a password is present', async () => {
  const r = await lab.evaluate(async () => ({
    without: (await encryptText('x', '')).payload.pwd,
    with: (await encryptText('x', 'phrase')).payload.pwd,
  }));
  assertEq(0, r.without, 'no password');
  assertEq(1, r.with, 'password present');
});

await test('the URL key is base64url-encoded, without padding', async () => {
  const key = await lab.evaluate(async () => (await encryptText('x', '')).urlKey);
  assertTrue(/^[A-Za-z0-9_-]+$/.test(key), `URL-safe characters: ${key}`);
  assertTrue(!key.includes('='), 'no padding character');
});

await test('base64url encoding survives a round trip on arbitrary bytes', async () => {
  const ok = await lab.evaluate(() => {
    for (let n = 0; n < 200; n++) {
      const src = crypto.getRandomValues(new Uint8Array(n));
      const back = b64decode(b64encode(src));
      if (back.length !== src.length) return false;
      for (let i = 0; i < n; i++) if (back[i] !== src[i]) return false;
    }
    return true;
  });
  assertTrue(ok, 'every length from 0 to 199 bytes');
});
