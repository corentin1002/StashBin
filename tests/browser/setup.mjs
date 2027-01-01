// Assertions, journeys that several files replay, and the signed-in browser they
// share.
import { existsSync, readFileSync } from 'node:fs';
import * as playwright from 'playwright';

export const BASE = process.env.STASHBIN_URL || 'http://127.0.0.1';
export const USER = process.env.STASHBIN_USER || 'tester';
export const PASS = process.env.STASHBIN_PASS || 'testpassword';
// "chromium", "firefox" or "webkit", the engine of Safari.
export const ENGINE = process.env.STASHBIN_BROWSER || 'chromium';

let passed = 0;
let skipped = 0;
const failures = [];
let currentGroup = '';

const c = (code, s) => `[${code}m${s}[0m`;

export function group(title) {
  currentGroup = title;
  console.log(`\n  ${c(1, title)}`);
}

/** What only Chromium's own tools can tell. Named in the report elsewhere. */
export async function chromiumTest(name, fn) {
  if (ENGINE === 'chromium') return test(name, fn);
  skipped++;
  console.log(`    - ${name} (Chromium only)`);
}

export async function test(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`    ${c(32, '✔')} ${name}`);
  } catch (err) {
    failures.push([currentGroup, name]);
    console.log(`    ${c(31, '✘')} ${name}`);
    // What this test was in the middle of must not reach the next ones, which
    // share the page: a made-up answer left in place fails them one by one.
    await context.setOffline(false);
    await Promise.all([context, page].map((where) => where.unrouteAll({ behavior: 'ignoreErrors' })));
    for (const line of String(err.message).split('\n')) {
      console.log(`        ${c(31, line)}`);
    }
  }
}

export function assertTrue(cond, what) {
  if (!cond) throw new Error(what);
}

export function assertEq(expected, actual, what) {
  if (expected !== actual) {
    const r = (v) => (typeof v === 'string' ? JSON.stringify(v.length > 120 ? v.slice(0, 120) + '…' : v) : String(v));
    throw new Error(`${what}\nattendu : ${r(expected)}\nobtenu  : ${r(actual)}`);
  }
}

export async function assertRejects(promise, what) {
  try {
    await promise;
  } catch {
    return;
  }
  throw new Error(`${what} (no error thrown)`);
}

// The two expiry fields speak the browser's own timezone.
export const pad = (n) => String(n).padStart(2, '0');
export const dateValue = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
export const timeValue = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;

// --- Navigation helpers ------------------------------------------------------

export async function login(page) {
  await page.goto(`${BASE}/login.php`);
  await page.fill('input[name="username"]', USER);
  await page.fill('input[name="password"]', PASS);
  await Promise.all([page.waitForURL('**/index.php'), page.click('button[type="submit"]')]);
}

/** Fills the creation form and returns the two links produced. */
export async function createSecret(page, { text, password = '', expire = '1h', burn = false, reads = burn ? '1' : '', at = null, file = null }) {
  await page.goto(`${BASE}/index.php`);
  await page.fill('#secret', text);
  if (file) await page.setInputFiles('#file', file);
  if (password) await page.fill('#password', password);
  await page.selectOption('#expire', expire);
  if (at) {
    await page.fill('#expire-date', dateValue(at));
    await page.fill('#expire-time', timeValue(at));
  }
  const offered = await page.locator(`#reads option[value="${reads}"]`).count();
  await page.selectOption('#reads', offered ? String(reads) : 'custom');
  if (!offered) await page.fill('#reads-custom', String(reads));
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  return {
    share: await page.inputValue('#share-link'),
    remove: await page.inputValue('#delete-link'),
  };
}

/** Opens a sharing link and returns the decrypted text displayed. */
export async function readSecret(context, link, { password = null, confirmBurn = false } = {}) {
  const page = await context.newPage();
  await page.goto(link);
  if (confirmBurn) {
    await page.waitForSelector('#burn-confirm:not(.hidden)', { timeout: 20000 });
    await page.click('#reveal-btn');
  }
  if (password !== null) {
    await page.waitForSelector('#password-prompt:not(.hidden)', { timeout: 20000 });
    await page.fill('#paste-password', password);
    await page.click('#password-form button[type="submit"]');
  }
  await page.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  const text = await page.textContent('#secret-text');
  await page.close();
  return text;
}

/** Waits until the reading page says this: it says "Loading…" first. */
export function statusSays(p, words) {
  return p.waitForFunction((w) => document.getElementById('status').textContent.includes(w), words, { timeout: 20000 });
}

/** Prints the report and returns the exit code. */
export function summary() {
  const total = passed + failures.length;
  // The count announced in tests/README.md, as in tests/lib.php.
  const readme = '/app/tests/README.md';
  const announced = existsSync(readme) && readFileSync(readme, 'utf8').match(/`browser\.test\.mjs` \| (\d+) \|/)?.[1];
  if (announced && Number(announced) !== total + skipped) {
    failures.push(['tests/README.md', `announces ${announced} browser tests, not ${total + skipped}`]);
  }
  console.log('');
  if (failures.length === 0) {
    console.log(`  ${c(32, `Browser tests: ${total} tests, all passed`)}`);
    return 0;
  }
  console.log(`  ${c(31, `Browser tests: ${total} tests, ${failures.length} failed`)}`);
  for (const [g, n] of failures) console.log(`    - ${g} / ${n}`);
  return 1;
}

// --- The browser --------------------------------------------------------------

// crypto.subtle only exists in a "secure context": HTTPS, or a loopback
// origin. Without one, WebCrypto is absent and the application cannot encrypt
// anything at all — which is what makes HTTPS mandatory in production, rather
// than a mere piece of advice. The runner therefore makes the browser share the
// application container's network namespace, so the address is 127.0.0.1: a
// secure context, with no certificate to make and no bypass flag.
export const browser = await playwright[ENGINE].launch();
// Language set explicitly: the interface now follows Accept-Language, and
// Chromium's default language varies from one image to the next. The labels
// expected below are the French ones.
export const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
export const page = await context.newPage();
await login(page);

// A page with no script of its own, given the cryptography as globals so that
// evaluate() can call it.
export const lab = await context.newPage();
await lab.goto(`${BASE}/login.php`);
await lab.evaluate(async () => Object.assign(globalThis, await import('/assets/js/crypto.js')));
