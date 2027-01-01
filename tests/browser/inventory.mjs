// The creator's list, as they see it.
import {
  BASE,
  ENGINE,
  assertEq,
  assertTrue,
  browser,
  context,
  createSecret,
  group,
  login,
  page,
  readSecret,
  test,
} from './setup.mjs';

group("The creator's inventory");

/** The identifier a sharing link carries, which is what names an entry. */
function idOf(link) {
  return new URL(link).searchParams.get('id');
}

await test('the top bar leads from one page to the other, and marks the current one', async () => {
  await page.goto(`${BASE}/index.php`);
  const current = () => page.locator('.tabs [aria-current="page"]').textContent();
  assertEq('Nouveau secret', await current(), 'on the creation page');
  await page.click('.tabs a[href^="secrets.php"]');
  await page.waitForURL('**/secrets.php*');
  assertEq('Mes secrets', await current(), 'on the inventory');
  await page.click('.tabs a[href^="index.php"]');
  await page.waitForURL('**/index.php*');
  assertEq(1, await page.locator('#create-form').count(), 'back on the creation form');
});

await test('the account menu closes when something else is pressed, or on Escape', async () => {
  await page.goto(`${BASE}/index.php`);
  const account = page.locator('#account-menu a[href^="account.php"]');
  assertTrue(!(await account.isVisible()), 'folded away at first');
  await page.click('#account-menu summary');
  assertTrue(await account.isVisible(), 'unfolded');
  await page.click('h1');
  assertTrue(!(await account.isVisible()), 'closed by pressing the page');
  await page.click('#account-menu summary');
  await page.keyboard.press('Escape');
  assertTrue(!(await account.isVisible()), 'closed by Escape');
});

await test('the sign-out button closes the session', async () => {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await own.newPage();
  await login(p);
  await p.click('#account-menu summary');
  await p.click('#account-menu form button');
  await p.waitForURL('**/login.php*');
  await p.goto(`${BASE}/index.php`);
  assertTrue(p.url().includes('login.php'), 'creation asks to sign in again');
  await own.close();
});

await test('unfolding an entry folds the previous one back', async () => {
  await createSecret(page, { text: 'un' });
  await createSecret(page, { text: 'deux' });
  await page.goto(`${BASE}/secrets.php`);
  const [first, second] = [0, 1].map((n) => page.locator('article.secret').nth(n));
  assertTrue(!(await first.locator('button').isVisible()), 'deleting takes unfolding the entry first');
  await first.locator('.row > summary').click();
  assertTrue(await first.locator('button').isVisible(), 'then it is offered');
  await second.locator('.row > summary').click();
  assertTrue(!(await first.locator('button').isVisible()), 'one entry open at a time');
});

await test('a secret just created heads the list, never read', async () => {
  const { share } = await createSecret(page, { text: 'à inventorier' });
  const id = idOf(share);

  await page.goto(`${BASE}/secrets.php`);
  const first = page.locator('article.secret').first();
  assertEq(id, (await first.locator('.ident').textContent()).trim(), 'newest first, named by its identifier');
  assertTrue((await first.locator('.badge.state').textContent()).includes('Jamais ouvert'), 'never read yet');
});

await test('a password-guarded secret says so in the list, like a single-use one', async () => {
  const guarded = await createSecret(page, { text: 'sous mot de passe', password: 'phrase' });
  const plain = await createSecret(page, { text: 'sans mot de passe' });

  await page.goto(`${BASE}/secrets.php`);
  const badges = (id) => page.locator('article.secret').filter({ hasText: id }).first().locator('.badges');
  assertTrue((await badges(idOf(guarded.share)).textContent()).includes('Mot de passe'), 'badge shown');
  assertTrue(!(await badges(idOf(plain.share)).textContent()).includes('Mot de passe'), 'and only where it applies');
});

await test('reading the secret turns the entry into "read once"', async () => {
  const { share } = await createSecret(page, { text: 'à lire' });
  await readSecret(context, share);

  await page.goto(`${BASE}/secrets.php`);
  const entry = page.locator('article.secret').filter({ hasText: idOf(share) }).first();
  assertTrue((await entry.locator('.badge.state').textContent()).includes('Ouvert une fois'), 'one read counted');
});

await test('the access log names the browser that came for the secret', async () => {
  const { share } = await createSecret(page, { text: 'à tracer' });
  await readSecret(context, share);

  await page.goto(`${BASE}/secrets.php`);
  const entry = page.locator('article.secret').filter({ hasText: idOf(share) }).first();
  await entry.locator('.row > summary').click();
  const log = await entry.locator('table').textContent();
  assertTrue(log.includes('Secret remis'), 'the access is listed');
  assertTrue(log.includes({ chromium: 'Chrome', firefox: 'Firefox', webkit: 'Safari' }[ENGINE]), `the browser is named (got: ${log})`);
});

await test('deleting from the list makes the link stop working', async () => {
  const { share } = await createSecret(page, { text: 'à supprimer' });
  const id = idOf(share);

  await page.goto(`${BASE}/secrets.php`);
  const target = page.locator('article.secret').filter({ hasText: id }).first();
  await target.locator('.row > summary').click();
  await target.locator('button').click();
  await page.waitForSelector('#notice');

  const after = page.locator('article.secret').filter({ hasText: id }).first();
  assertTrue((await after.locator('.badge.state').textContent()).includes('Supprimé'), 'entry reads as deleted');

  const reader = await context.newPage();
  await reader.goto(share);
  await reader.waitForFunction(
    () => !document.getElementById('status').textContent.includes('Chargement'),
    null,
    { timeout: 20000 },
  );
  assertTrue((await reader.textContent('#status')).includes('n’existe pas ou plus'), 'the reader gets nothing');
  await reader.close();
});

await test('the list says how many reads a secret has left', async () => {
  const { share } = await createSecret(page, { text: 'compté', reads: 3 });
  const badges = async () => {
    await page.goto(`${BASE}/secrets.php`);
    return page.locator('article.secret').filter({ hasText: idOf(share) }).first().locator('.badges').innerText();
  };
  assertTrue((await badges()).includes('Encore 3 lectures'), 'three');
  await readSecret(context, share, { confirmBurn: true });
  await readSecret(context, share, { confirmBurn: true });
  assertTrue((await badges()).includes('Encore 1 lecture'), 'then one');
  await readSecret(context, share, { confirmBurn: true });
  const last = await badges();
  assertTrue(last.includes('Détruit après ouverture') && !last.includes('Encore'), `then none (${last})`);
});

await test('a burned secret is reported as destroyed, and the replay is logged', async () => {
  const { share } = await createSecret(page, { text: 'usage unique', burn: true });
  await readSecret(context, share, { confirmBurn: true });

  // Coming back to a spent link is exactly what a chat application's link
  // preview does to a single-use secret.
  const late = await context.newPage();
  await late.goto(share);
  await late.waitForFunction(
    () => !document.getElementById('status').textContent.includes('Chargement'),
    null,
    { timeout: 20000 },
  );
  await late.close();

  await page.goto(`${BASE}/secrets.php`);
  const entry = page.locator('article.secret').filter({ hasText: idOf(share) }).first();
  assertTrue((await entry.locator('.badge.state').textContent()).includes('Détruit après ouverture'), 'reported as burned');
  await entry.locator('.row > summary').click();
  const log = await entry.locator('table').textContent();
  assertTrue(log.includes('Lien rejoué'), 'the replay is in the log');
});

await test('one button clears every finished entry at once', async () => {
  // Expired entries pile up on their own; removing them one at a time is what
  // this button exists to spare.
  const live = idOf((await createSecret(page, { text: 'toujours valide', expire: '1m' })).share);
  const spent = [];
  for (const text of ['fini 1', 'fini 2']) {
    const { share } = await createSecret(page, { text, burn: true });
    await readSecret(context, share, { confirmBurn: true });
    spent.push(idOf(share));
  }

  await page.goto(`${BASE}/secrets.php`);
  const sweep = page.locator('button[command="show-modal"][commandfor="clear"]');
  assertTrue((await sweep.textContent()).includes('Vider l’historique'), 'the sweep is offered');
  await sweep.click();
  assertTrue((await page.textContent('#clear-text')).includes('journal de leurs accès'), 'asked first');
  await page.click('#clear .danger');
  await page.waitForSelector('#notice');

  const notice = await page.locator('#notice').textContent();
  assertTrue(notice.includes('retirées'), `the sweep says what it took (got: ${notice})`);
  for (const id of spent) {
    assertEq(0, await page.locator('article.secret').filter({ hasText: id }).count(), `${id} swept`);
  }
  assertEq(1, await page.locator('article.secret').filter({ hasText: live }).count(), 'the live secret stays');
  assertEq(0, await page.locator('button[command="show-modal"][commandfor="clear"]').count(), 'nothing left to sweep, no button');
});

await test('dates are shown in the reader\'s own timezone', async () => {
  // Instants are stored in UTC because the server cannot know where anyone is;
  // the browser can, so it is what puts them back into local time.
  const tokyo = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', timezoneId: 'Asia/Tokyo' });
  const p = await tokyo.newPage();
  await login(p);
  const { share } = await createSecret(p, { text: 'lu depuis Tokyo' });

  await p.goto(`${BASE}/secrets.php`);
  const entry = p.locator('article.secret').filter({ hasText: idOf(share) }).first();
  const first = entry.locator('.facts time').first();
  const [iso, text] = [await first.getAttribute('datetime'), (await first.textContent()).trim()];

  const expected = new Date(iso).toLocaleString('fr-FR', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Tokyo' });
  assertEq(expected, text, 'rendered in Tokyo time');
  assertTrue(!text.includes('UTC'), 'and no longer announced as UTC');
  await tokyo.close();
});

await test('an entry can be removed from the history once the secret is gone', async () => {
  const { share } = await createSecret(page, { text: 'éphémère', burn: true });
  const id = idOf(share);
  await readSecret(context, share, { confirmBurn: true });

  await page.goto(`${BASE}/secrets.php`);
  const target = page.locator('article.secret').filter({ hasText: id }).first();
  await target.locator('.row > summary').click();
  await target.locator('button').click();
  await page.waitForSelector('#notice');
  assertEq(0, await page.locator('article.secret').filter({ hasText: id }).count(), 'entry gone from the list');
});
