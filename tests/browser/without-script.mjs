// What a visitor without JavaScript is told, and what still works.
import {
  BASE,
  PASS,
  USER,
  assertEq,
  assertTrue,
  browser,
  context,
  createSecret,
  group,
  login,
  page,
  test,
} from './setup.mjs';

group('Without JavaScript');

// Encryption and decryption happen in the browser: two of the five pages cannot
// work without a script, and the honest thing is to say so rather than present
// a button that does nothing. The other three do work, and must keep working.
const scriptless = await browser.newContext({
  ignoreHTTPSErrors: true, locale: 'fr-FR', timezoneId: 'Asia/Tokyo', javaScriptEnabled: false,
});

/** Opens a page in the scriptless context, whose session is already open. */
async function scriptlessPage(path) {
  const p = await scriptless.newPage();
  await p.goto(`${BASE}${path}`);
  return p;
}

await test('signing in still works, being a plain form', async () => {
  // Done once for the whole group: the context keeps the session afterwards,
  // and login.php would only redirect.
  const p = await scriptless.newPage();
  await p.goto(`${BASE}/login.php`);
  await p.fill('input[name="username"]', USER);
  await p.fill('input[name="password"]', PASS);
  await Promise.all([p.waitForURL('**/index.php'), p.click('button[type="submit"]')]);
  assertTrue(p.url().includes('index.php'), 'the session opened without a script');
  await p.close();
});

await test('the creation page says it cannot encrypt anything', async () => {
  const p = await scriptlessPage('/index.php');
  const notice = await p.locator('noscript p.warn').textContent();
  assertTrue(notice.includes('JavaScript'), `the reason is named (got: ${notice})`);
  await p.close();
});

await test('the reading page says so too, instead of loading for ever', async () => {
  const p = await scriptlessPage(`/view.php?id=${'a'.repeat(16)}#clef`);
  const notice = await p.locator('noscript p.warn').textContent();
  assertTrue(notice.includes('JavaScript'), `the reason is named (got: ${notice})`);
  // "Loading…" is written by the script: with none, nothing is promised.
  assertEq('', (await p.textContent('#status')).trim(), 'no loading message left hanging');
  await p.close();
});

await test('the deletion page says why its button stays off', async () => {
  const p = await scriptlessPage(`/delete.php?id=${'a'.repeat(16)}#jeton`);
  assertTrue((await p.locator('noscript p.warn').textContent()).includes('JavaScript'), 'the reason is named');
  assertTrue(await p.isDisabled('#delete-btn'), 'no button that would do nothing');
  await p.close();
});

await test('no such notice shows when a script does run', async () => {
  // <noscript> is inert with scripting on, but the pages are what has to prove
  // it: a notice permanently on screen would be worse than none.
  await page.goto(`${BASE}/index.php`);
  assertEq(0, await page.locator('p.warn:visible').count(), 'nothing on the creation page');
  await page.goto(`${BASE}/view.php?id=${'a'.repeat(16)}#${'k'.repeat(43)}`);
  assertEq(0, await page.locator('p.warn:visible').count(), 'nor on the reading page');
  await page.goto(`${BASE}/delete.php?id=${'a'.repeat(16)}#jeton`);
  assertEq(0, await page.locator('noscript p').count(), 'nor on the deletion page');
});

await test('the inventory works, and its dates fall back to UTC', async () => {
  // The one page that degrades rather than stops: everything is server-side
  // except the timezone conversion.
  await createSecret(page, { text: 'à inventorier' });
  const p = await scriptlessPage('/secrets.php');
  assertTrue(await p.locator('article.secret').count() > 0, 'the list is drawn');
  await p.locator('article.secret summary').first().click();
  assertTrue(await p.locator('article.secret button').first().isVisible(), 'and still unfolds its buttons');
  await p.click('#account-menu summary');
  assertTrue(await p.locator('#account-menu form button').isVisible(), 'as does the account menu');

  const first = p.locator('article.secret .facts time').first();
  const [iso, text] = [await first.getAttribute('datetime'), (await first.textContent()).trim()];
  assertTrue(text.endsWith('UTC'), `UTC fallback shown (got: ${text})`);
  assertEq(new Date(iso).toISOString().slice(0, 16).replace('T', ' ') + ' UTC', text, 'and it is the right instant');
  await p.close();
});

await test('the about page is complete, without a button that would do nothing', async () => {
  const p = await scriptlessPage('/about.php');
  assertTrue(await p.locator('#install li').first().isVisible(), 'how to install is written out');
  assertEq(0, await p.locator('[data-install]:visible').count(), 'no installation button');
  await p.close();
});

await test('creating an administrator is confirmed on a page of its own', async () => {
  const p = await scriptlessPage('/invitations.php');
  await p.fill('#create-user input[name="username"]', 'scriptless-chief');
  await p.check('#create-user input[name="admin"]');
  await p.click('#create-user button');
  assertTrue((await p.textContent('#ask-admin')).includes('Nommer scriptless-chief administrateur\u00A0?'), 'asked');
  assertEq(0, await p.locator('.invitation', { hasText: 'scriptless-chief' }).count(), 'nothing created yet');
  await p.click('#ask-admin button');
  assertEq(1, await p.locator('.invitation', { hasText: 'scriptless-chief' }).count(), 'created once confirmed');
  await p.close();
});

await scriptless.close();
