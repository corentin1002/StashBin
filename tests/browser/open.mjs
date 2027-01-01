// An instance open to all, without accounts: a second one, started by tests/run.sh
// with STASHBIN_AUTH=0. What it answers is in tests/noauth.test.php; here, what a
// visitor sees.
import { assertEq, assertTrue, browser, group, readSecret, statusSays, test } from './setup.mjs';

const OPEN = process.env.STASHBIN_OPEN_URL || 'http://127.0.0.1:8097';

group('An instance open to all');

const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
const p = await own.newPage();

await test('a visitor creates a secret, somebody reads it, and its deletion link takes it back', async () => {
  await p.goto(`${OPEN}/index.php`);
  assertEq(0, await p.locator('#account-menu').count(), 'no account anywhere');
  await p.getByLabel('Texte', { exact: true }).fill('pour tous');
  await p.selectOption('#reads', '');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)');
  const [share, remove] = [await p.inputValue('#share-link'), await p.inputValue('#delete-link')];
  assertEq('pour tous', await readSecret(own, share), 'read');

  const q = await own.newPage();
  await q.goto(remove);
  await q.click('#delete-btn');
  await q.waitForSelector('#delete-outcome.ok');
  await q.goto('about:blank');
  await q.goto(share);
  await statusSays(q, 'n’existe pas');
  assertEq(0, await q.locator('#log-notice').count(), 'no log is announced, there is none');
  await q.close();
  await p.dispatchEvent('#share-link', 'copy');
});

await test('a page left open too long still sends its text', async () => {
  await p.goto(`${OPEN}/index.php`);
  await p.fill('#secret', 'longtemps');
  await p.selectOption('#reads', '');
  await own.clearCookies();
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)');
  assertEq('longtemps', await readSecret(own, await p.inputValue('#share-link')), 'read');
  await p.dispatchEvent('#share-link', 'copy');
});

await own.close();
