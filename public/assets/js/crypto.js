// All of StashBin's cryptography. Nothing here touches the page, so that it can
// be read, and tested, on its own.

// What OWASP recommends for PBKDF2-SHA256. Written into each payload, so that
// raising it never makes an older secret unreadable.
export const PBKDF2_ITERATIONS = 600000;

export function b64encode(buf) {
  const bytes = new Uint8Array(buf);
  let binary = '';
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
  }
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

export function b64decode(str) {
  const binary = atob(str.replace(/-/g, '+').replace(/_/g, '/'));
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

// 32 bytes in base64url, without padding: what encryptText() puts in a link.
// A key cut short by a chat application, or carrying the full stop that ended
// the sentence, decrypts nothing — and has to be recognised before a single-use
// secret is fetched, since fetching is what destroys it.
export function isLinkKey(str) {
  return /^[A-Za-z0-9_-]{43}$/.test(str);
}

// Absent outside a secure context: over plain HTTP the browser offers no
// cryptography at all.
export function canDecrypt() {
  return Boolean(globalThis.crypto && crypto.subtle);
}

// Derives the AES key from the URL key and the optional password. The server
// sees neither.
export async function deriveKey(urlKeyBytes, password, salt, iterations) {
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

export async function encryptText(text, password) {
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

export async function decryptPayload(payload, urlKeyStr, password) {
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
