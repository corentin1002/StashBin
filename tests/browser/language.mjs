// The interface in the language of the browser.
import {
  BASE,
  another,
  PASS,
  USER,
  assertEq,
  assertTrue,
  browser,
  createSecret,
  group,
  login,
  page,
  readSecret,
  test,
} from './setup.mjs';

group('Interface language');

// Fresh contexts: the one used by the previous tests carries an open session,
// and login.php would then redirect to the creation page.
const english = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US' });
const french = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });

await test('an English-speaking browser gets the interface in English', async () => {
  const p = await english.newPage();
  await p.goto(`${BASE}/login.php`);
  assertEq('en', await p.getAttribute('html', 'lang'), 'language declared in the page');
  assertTrue((await p.textContent('button[type="submit"]')).includes('Sign in'), 'button translated');
  await p.close();
});

await test('a French-speaking browser still gets the interface in French', async () => {
  const p = await french.newPage();
  await p.goto(`${BASE}/login.php`);
  assertEq('fr', await p.getAttribute('html', 'lang'), 'language declared in the page');
  assertTrue((await p.textContent('button[type="submit"]')).includes('Se connecter'), 'button in French');
  await p.close();
});

await test('a browser asking for an untranslated language gets English', async () => {
  // The fallback must be a real language: served empty, the interface would
  // show its key identifiers.
  const swahili = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'sw-KE' });
  const p = await swahili.newPage();
  await p.goto(`${BASE}/login.php`);
  assertEq('en', await p.getAttribute('html', 'lang'), 'English served for want of Swahili');
  assertTrue((await p.textContent('button[type="submit"]')).includes('Sign in'), 'button in English');
  assertTrue(!(await p.content()).includes('login.submit'), 'no raw key displayed');
  await p.close();
  await swahili.close();
});

await test('the "lang" parameter outranks the browser language', async () => {
  // A context of its own: the choice is remembered.
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'en-US' });
  const p = await own.newPage();
  await p.goto(`${BASE}/login.php?lang=fr`);
  assertEq('fr', await p.getAttribute('html', 'lang'), 'explicit choice honoured');
  await own.close();
});

await test('the messages the JavaScript produces are translated too', async () => {
  // The client's dictionary comes from the page: that is the path being
  // checked here, not a second set of strings embedded in the script.
  const p = await english.newPage();
  await p.goto(`${BASE}/view.php?id=${'z'.repeat(16)}#${'k'.repeat(43)}`);
  await p.waitForFunction(() => !document.getElementById('status').textContent.includes('Loading'), null, { timeout: 20000 });
  const status = await p.textContent('#status');
  assertTrue(status.includes('does not exist any more'), `message in English (got: ${status})`);
  await p.close();
});

await test('the creation journey works identically in English', async () => {
  // Translation must change nothing about the encryption: the text read back
  // must be exactly the one typed in.
  const p = await english.newPage();
  await p.goto(`${BASE}/login.php`);
  await p.fill('input[name="username"]', USER);
  await p.fill('input[name="password"]', PASS);
  await Promise.all([p.waitForURL('**/index.php'), p.click('button[type="submit"]')]);

  const secret = 'English interface, French secret — éàü 🔐';
  await p.fill('#secret', secret);
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  const link = await p.inputValue('#share-link');
  await p.close();

  assertEq(secret, await readSecret(english, link, { confirmBurn: true }), 'text returned unchanged');
});

await test('changing language keeps the key of the secret, until it is read for the only time', async () => {
  const text = 'gelesen auf Deutsch';
  const { share } = await createSecret(page, { text, burn: true });
  const p = await english.newPage();
  await p.goto(share);
  await p.waitForSelector('#burn-confirm:not(.hidden)', { timeout: 20000 });
  await p.click('#languages summary');
  await p.click('#languages a[lang="de"]');
  await p.waitForSelector('html[lang="de"]');
  assertEq(new URL(share).hash, new URL(p.url()).hash, 'the key followed');
  await p.waitForSelector('#burn-confirm:not(.hidden)', { timeout: 20000 });
  await p.click('#reveal-btn');
  await p.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  assertEq(text, await p.textContent('#secret-text'), 'decrypted');
  assertTrue(!(await p.isVisible('#languages')), 'loading the page again would lose it');
  await p.close();
});

await test('changing language is not offered while a secret is being typed', async () => {
  const p = await english.newPage();
  await p.goto(`${BASE}/index.php`);
  assertTrue(await p.isVisible('#languages'), 'offered on an empty form');
  await p.fill('#secret', 'half written');
  assertTrue(!(await p.isVisible('#languages')), 'not once there is something to lose');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertTrue(!(await p.isVisible('#languages')), 'nor next to links shown only once');
  await another(p);
  assertTrue(await p.isVisible('#languages'), 'back with the empty form');
  await p.close();
});

await french.close();
await english.close();
