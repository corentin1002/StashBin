// The creator's list, as they see it.
import {
  BASE,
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
  const account = page.locator('.menu a');
  assertTrue(!(await account.isVisible()), 'folded away at first');
  await page.click('.menu summary');
  assertTrue(await account.isVisible(), 'unfolded');
  await page.click('h1');
  assertTrue(!(await account.isVisible()), 'closed by pressing the page');
  await page.click('.menu summary');
  await page.keyboard.press('Escape');
  assertTrue(!(await account.isVisible()), 'closed by Escape');
});

await test('the sign-out button closes the session', async () => {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await own.newPage();
  await login(p);
  await p.click('.menu summary');
  await p.click('.menu button');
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
  await first.locator('summary').click();
  assertTrue(await first.locator('button').isVisible(), 'then it is offered');
  await second.locator('summary').click();
  assertTrue(!(await first.locator('button').isVisible()), 'one entry open at a time');
});

await test('a secret just created heads the list, never read', async () => {
  const { share } = await createSecret(page, { text: 'à inventorier' });
  const id = idOf(share);

  await page.goto(`${BASE}/secrets.php`);
  const first = page.locator('article.secret').first();
  assertEq(id, (await first.locator('.ident').textContent()).trim(), 'newest first, named by its identifier');
  assertTrue((await first.locator('.badge.state').textContent()).includes('Jamais consulté'), 'never read yet');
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
  assertTrue((await entry.locator('.badge.state').textContent()).includes('Consulté une fois'), 'one read counted');
});

await test('the access log names the browser that came for the secret', async () => {
  const { share } = await createSecret(page, { text: 'à tracer' });
  await readSecret(context, share);

  await page.goto(`${BASE}/secrets.php`);
  const entry = page.locator('article.secret').filter({ hasText: idOf(share) }).first();
  await entry.locator('summary').click();
  const log = await entry.locator('table').textContent();
  assertTrue(log.includes('Secret remis'), 'the access is listed');
  assertTrue(log.includes('HeadlessChrome') || log.includes('Chrome'), `the browser is named (got: ${log})`);
});

await test('deleting from the list makes the link stop working', async () => {
  const { share } = await createSecret(page, { text: 'à supprimer' });
  const id = idOf(share);

  await page.goto(`${BASE}/secrets.php`);
  const target = page.locator('article.secret').filter({ hasText: id }).first();
  await target.locator('summary').click();
  await target.locator('button').click();
  await page.waitForURL('**/secrets.php?done=deleted');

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
  assertTrue((await entry.locator('.badge.state').textContent()).includes('Détruit après lecture'), 'reported as burned');
  await entry.locator('summary').click();
  const log = await entry.locator('table').textContent();
  assertTrue(log.includes('Lien rejoué'), 'the replay is in the log');
});

await test('one button clears every finished entry at once', async () => {
  // Expired entries pile up on their own; removing them one at a time is what
  // this button exists to spare.
  const live = idOf((await createSecret(page, { text: 'toujours valide', expire: 'never' })).share);
  const spent = [];
  for (const text of ['fini 1', 'fini 2']) {
    const { share } = await createSecret(page, { text, burn: true });
    await readSecret(context, share, { confirmBurn: true });
    spent.push(idOf(share));
  }

  await page.goto(`${BASE}/secrets.php`);
  const sweep = page.locator('form.sweep button');
  assertTrue((await sweep.textContent()).includes("Vider l'historique"), 'the sweep is offered');
  await sweep.click();
  await page.waitForURL(/secrets\.php\?done=cleared/);

  const notice = await page.locator('#notice').textContent();
  assertTrue(notice.includes('retirées'), `the sweep says what it took (got: ${notice})`);
  for (const id of spent) {
    assertEq(0, await page.locator('article.secret').filter({ hasText: id }).count(), `${id} swept`);
  }
  assertEq(1, await page.locator('article.secret').filter({ hasText: live }).count(), 'the live secret stays');
  assertEq(0, await page.locator('form.sweep').count(), 'nothing left to sweep, no button');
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
  await target.locator('summary').click();
  await target.locator('button').click();
  await page.waitForURL('**/secrets.php?done=forgotten');
  assertEq(0, await page.locator('article.secret').filter({ hasText: id }).count(), 'entry gone from the list');
});

// ---------------------------------------------------------------------------
group('Titles, which stay in the browser');

/** Creates a secret with a title; the form keeps nothing else of note. */
async function createTitled(p, title, text = 'x') {
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', text);
  await p.fill('#title', title);
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  return p.inputValue('#share-link');
}
const entryOf = (p, link) => p.locator(`article.secret[data-id="${idOf(link)}"]`);
const storedTitles = (p) => p.evaluate(() => Object.values(localStorage));

const titled = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
const sent = [];
titled.on('request', (req) => sent.push(`${req.url()}\n${JSON.stringify(req.headers())}\n${req.postData() ?? ''}`));
const own = await titled.newPage();
await login(own);

await test('a title names the entry in the list, and is never sent', async () => {
  const title = 'title-to-look-for <b>bold</b>';
  const link = await createTitled(own, `  ${title} `);
  await own.goto(`${BASE}/secrets.php`);
  assertEq(title, await entryOf(own, link).locator('.title').textContent(), 'shown as typed, markup included');
  assertTrue((await entryOf(own, link).textContent()).includes(idOf(link)), 'beside the identifier');

  const reader = await titled.newPage();
  await reader.goto(link);
  await reader.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  assertTrue(!(await reader.textContent('body')).includes('title-to-look-for'), 'the reading page does not show it');
  await reader.close();
  await entryOf(own, link).locator('summary').click();
  await entryOf(own, link).locator('button[value="delete"]').click();
  assertEq(title, await entryOf(own, link).locator('.title').textContent(), 'kept while the entry is there');
  assertTrue(sent.some((r) => r.includes('"ct"')), 'the creation was observed');
  assertEq(0, sent.filter((r) => r.includes('title-to-look-for')).length, 'requests carrying the title');

  await page.goto(`${BASE}/secrets.php`);
  assertEq(1, await entryOf(page, link).count(), 'the same account elsewhere lists the secret');
  assertEq(0, await entryOf(page, link).locator('.title').count(), 'without its title');
});

await test('the title is optional, and does not carry over to the next secret', async () => {
  const first = await createTitled(own, 'only for the first');
  await own.click('#new-paste');
  assertEq('', await own.inputValue('#title'), 'emptied');
  await own.fill('#secret', 'untitled');
  await own.click('#submit-btn');
  await own.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  const second = await own.inputValue('#share-link');
  await own.goto(`${BASE}/secrets.php`);
  assertEq(1, await entryOf(own, first).locator('.title').count(), 'the first has one');
  assertEq(0, await entryOf(own, second).locator('.title').count(), 'the second has none');
});

await test('a title goes away with its entry', async () => {
  const link = await createTitled(own, 'to be forgotten');
  const swept = await createTitled(own, 'to be swept');
  await own.goto(`${BASE}/secrets.php`);
  for (const action of ['delete', 'forget']) {
    await entryOf(own, link).locator('summary').click();
    await entryOf(own, link).locator(`button[value="${action}"]`).click();
  }
  assertEq(0, await entryOf(own, link).count(), 'forgotten');
  assertTrue(!(await storedTitles(own)).includes('to be forgotten'), 'and its title with it');
  assertTrue((await storedTitles(own)).includes('to be swept'), 'the others are kept');

  await entryOf(own, swept).locator('summary').click();
  await entryOf(own, swept).locator('button[value="delete"]').click();
  await own.click('button[value="clear"]');
  await own.waitForURL('**done=cleared**');
  assertTrue(!(await storedTitles(own)).includes('to be swept'), 'sweeping does the same');
});

await test('somebody else using the same browser does not erase them', async () => {
  const link = await createTitled(own, 'still mine');
  await page.goto(`${BASE}/invitations.php`);
  await page.fill('#create-user input[name="username"]', 'browser-neighbour');
  await page.click('#create-user button');
  const invitation = await page.inputValue('#invitation-link');

  await titled.clearCookies();
  await own.goto(invitation);
  await own.fill('input[name="new"]', 'neighbour password');
  await own.fill('input[name="again"]', 'neighbour password');
  await own.click('button[type="submit"]');
  await own.goto(`${BASE}/login.php`);
  await own.fill('input[name="username"]', 'browser-neighbour');
  await own.fill('input[name="password"]', 'neighbour password');
  await Promise.all([own.waitForURL('**/index.php'), own.click('button[type="submit"]')]);
  await own.goto(`${BASE}/secrets.php`);
  assertEq(0, await own.locator('article.secret').count(), 'their own list is empty');

  await titled.clearCookies();
  await login(own);
  await own.goto(`${BASE}/secrets.php`);
  assertEq('still mine', await entryOf(own, link).locator('.title').textContent(), 'found again');
});

await test('a browser that refuses to keep a title says so, and the secret is created', async () => {
  const p = await titled.newPage();
  await p.addInitScript(() => { Storage.prototype.setItem = () => { throw new Error('refused'); }; });
  assertTrue((await createTitled(p, 'lost')).includes('#'), 'the link is there');
  assertTrue(await p.isVisible('#title-lost'), 'and the loss is said');
  await p.close();
});
await titled.close();
