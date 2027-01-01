// What happens to a secret on its author's side, before and after it is sent.
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright';
import {
  BASE, PASS, USER, another, assertEq, assertTrue, browser, chromiumTest, context, createSecret, group, login, page, readSecret, test,
} from './setup.mjs';

group('Writing a secret');

await test('nothing of a secret stays in the form once it has its link', async () => {
  const p = await context.newPage();
  await createSecret(p, { text: 'à ne pas laisser traîner', password: 'ni ceci' });
  assertEq('|', await p.evaluate(() => [...document.querySelectorAll('#secret, #password')].map((el) => el.value).join('|')), 'emptied');
  await p.goto(`${BASE}/about.php`);
  await p.goBack();
  await p.waitForSelector('#submit-btn:enabled');
  assertEq('|', await p.evaluate(() => [...document.querySelectorAll('#secret, #password')].map((el) => el.value).join('|')), 'and going back brings nothing again');
  await p.close({ runBeforeUnload: false });
});

await chromiumTest('the browser does not write what is typed to its disk', async () => {
  const profile = mkdtempSync(join(tmpdir(), 'profile-'));
  const marker = 'MARKER-typed-and-left';
  // The whole browser: the lighter one that tests use keeps nothing to open again.
  const own = await chromium.launchPersistentContext(profile, { channel: 'chromium', ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await own.newPage();
  await login(p);
  await p.fill('#secret', marker);
  await p.fill('#password', `${marker}-password`);
  await p.click('#password-reveal');
  await p.waitForTimeout(4000);
  await own.close();
  const found = readdirSync(profile, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => join(entry.parentPath, entry.name))
    .filter((file) => {
      const held = readFileSync(file);
      return held.includes(marker) || held.includes(Buffer.from(marker, 'utf16le'));
    });
  rmSync(profile, { recursive: true });
  assertEq('', found.join(), 'not in any file of its profile');
});

await test('neither the spelling nor the translation of a browser gets hold of the secret', async () => {
  await page.goto(`${BASE}/index.php`);
  assertEq('false,false', await page.evaluate(() => [...document.querySelectorAll('#secret, #password')].map((el) => el.spellcheck).join()), 'not checked while it is written');
  const { share } = await createSecret(page, { text: 'Blue house 42' });
  const p = await context.newPage();
  await p.goto(share);
  await p.waitForSelector('#content:not(.hidden)');
  assertEq('false', await p.evaluate(() => String(document.getElementById('secret-text').translate)), 'nor translated when it is read');
  await p.close();
});

await test('what is being sent can no longer be changed', async () => {
  const p = await context.newPage();
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', 'ce qui part');
  let go;
  const held = new Promise((done) => { go = done; });
  await p.route('**/api.php', async (route) => { await held; await route.continue(); });
  await p.focus('#submit-btn');
  await p.keyboard.press('Enter');
  await p.waitForSelector('#submit-btn:disabled');
  await p.locator('#secret').click({ force: true, timeout: 1000 }).catch(() => {});
  await p.keyboard.type(' et ce qui ne part pas');
  assertEq('ce qui part', await p.inputValue('#secret'), 'the text stays as it was');
  go();
  await p.waitForSelector('#result:not(.hidden)');
  assertEq('ce qui part', await readSecret(context, await p.inputValue('#share-link'), { confirmBurn: true }), 'and that is what is read');

  await another(p);
  await p.unroute('**/api.php');
  await p.route('**/api.php', (route) => route.fulfill({ status: 400, json: { code: 'bad_payload', error: 'non' } }));
  await p.fill('#secret', 'refusé');
  await p.click('#submit-btn');
  await p.waitForSelector('#create-error:not(.hidden)');
  await p.keyboard.press('Shift+Tab');
  await p.fill('#secret', 'corrigé');
  assertEq('corrigé', await p.inputValue('#secret'), 'a refusal gives the form back');
  await p.close({ runBeforeUnload: false });
});

await test('another secret starts from the usual choices, lifetime included', async () => {
  await createSecret(page, { text: 'longtemps', expire: '1m', reads: 5 });
  await another(page);
  const usual = await page.evaluate(() => [...document.querySelectorAll('#expire, #reads')].every((list) => list.selectedOptions[0].defaultSelected));
  assertTrue(usual, 'and not from the previous ones');
});

await test('a code that cannot be drawn does not take the link with it', async () => {
  const p = await context.newPage();
  await p.addInitScript(() => { delete Array.prototype.at; });
  const { share } = await createSecret(p, { text: 'sans dessin' });
  assertTrue(await p.isHidden('#qr'), 'no code');
  assertEq('sans dessin', await readSecret(context, share), 'but a link');
  await p.close();
});

await test('a page whose script does not arrive says so, and only then', async () => {
  const sound = await context.newPage();
  await sound.goto(`${BASE}/index.php`);
  await sound.waitForSelector('#submit-btn:enabled');
  assertEq(0, await sound.locator('#unfinished').count(), 'nothing where all of it did');
  await sound.close();

  const cut = await Promise.all(['index.php', 'view.php?id=AAAAAAAAAAAAAAAA#x', 'delete.php?id=AAAAAAAAAAAAAAAA#x'].map(async (path) => {
    const p = await context.newPage();
    // What both kinds of page need.
    await p.route('**/i18n.js*', (route) => route.abort());
    await p.goto(`${BASE}/${path}`);
    assertTrue(!(await p.isVisible('#unfinished')), `${path}: not before giving it time`);
    await p.waitForSelector('#unfinished', { state: 'visible', timeout: 15000 });
    await p.close({ runBeforeUnload: false });
    return path;
  }));
  assertEq(3, cut.length, 'on each page that needs one');
});

await test('pulling the page down does not load it again where something would be lost', async () => {
  const pull = () => page.evaluate(() => getComputedStyle(document.documentElement).overscrollBehaviorY);
  await page.goto(`${BASE}/index.php`);
  assertEq('contain', await pull(), 'while writing');
  await page.goto(`${BASE}/view.php`);
  assertEq('contain', await pull(), 'while reading');
  await page.goto(`${BASE}/secrets.php`);
  assertEq('auto', await pull(), 'elsewhere it does what it always does');
});

await test('each button that copies or shows says what', async () => {
  await createSecret(page, { text: 'nommés', password: 'x' });
  for (const name of ['Copier Lien de partage', 'Copier Mot de passe', 'Afficher Mot de passe']) {
    assertEq(1, await page.locator('#result').getByRole('button', { name, exact: true }).count(), name);
  }
});

group('Once it is created');

await test('the page says until when it can be read, and how many times', async () => {
  const says = () => page.textContent('#result-limits');
  await createSecret(page, { text: 'x', expire: '1d', burn: true });
  const tomorrow = new Date(Date.now() + 86400000).toLocaleDateString('fr-FR', { dateStyle: 'long' });
  assertTrue((await says()).includes(tomorrow) && (await says()).includes('une seule fois'), await says());
  // What an instance that offers it would answer.
  await page.route('**/api.php', async (route) => {
    const res = await route.fetch();
    await route.fulfill({ response: res, json: { ...await res.json(), expires: null } });
  });
  await createSecret(page, { text: 'x', expire: '1d', reads: 3 });
  await page.unroute('**/api.php');
  assertEq('N’expire jamais. Lisible 3 fois.', await says(), 'a number of times');
  await createSecret(page, { text: 'x', expire: '1h' });
  assertTrue((await says()).includes('autant de fois'), 'or no limit');
});

await test('untouched, the form makes a secret that is read once, and says what no limit means', async () => {
  await page.goto(`${BASE}/index.php`);
  assertEq('1', await page.inputValue('#reads'), 'a single time');
  assertTrue(await page.isHidden('#reads-open') && await page.isVisible('#reads-help'), 'with what that means');
  await page.selectOption('#reads', '');
  assertTrue(await page.isVisible('#reads-open') && await page.isHidden('#reads-help'), 'and another warning without a limit');
});

await test('there is one link to send, and deleting is done from the list', async () => {
  await createSecret(page, { text: 'un seul lien' });
  assertEq(1, await page.locator('#result input[type="text"]').count(), 'no other link to send by mistake');
  await page.locator('#result').getByRole('link', { name: 'Mes secrets' }).click();
  await page.waitForURL('**/secrets.php*');
});

await test('a link nobody has copied is not let go without a question', async () => {
  const p = await context.newPage();
  const asked = [];
  p.on('dialog', (d) => { asked.push(d.type()); d.dismiss(); });
  const make = async () => {
    await p.fill('#secret', 'à ne pas perdre');
    await p.click('#submit-btn');
    await p.waitForSelector('#result:not(.hidden)');
  };
  const leave = async () => {
    asked.length = 0;
    await p.evaluate(() => setTimeout(() => window.location.reload(), 0));
    await p.waitForTimeout(700);
    return asked.join();
  };
  await p.goto(`${BASE}/index.php`);
  await make();
  assertEq('beforeunload', await leave(), 'the browser asks before leaving');
  const link = await p.inputValue('#share-link');
  await p.click('#new-paste');
  await p.getByRole('alertdialog').getByRole('button', { name: 'Annuler' }).click();
  assertEq(link, await p.inputValue('#share-link'), 'nor does the button drop it at once');
  await p.click('#new-paste');
  await p.getByRole('alertdialog').getByRole('button', { name: 'Continuer sans le lien' }).click();
  assertTrue(await p.isVisible('#create-form') && await p.isHidden('#result'), 'unless one insists');
  assertEq('', await p.inputValue('#share-link'), 'and it is then forgotten');

  // Each way of taking it is enough.
  for (const [how, take] of Object.entries({
    'by hand': async () => { await p.focus('#share-link'); await p.evaluate(() => { document.getElementById('share-link').select(); document.execCommand('copy'); }); },
    'its code': () => p.click('#qr summary'),
  })) {
    await make();
    await take();
    await p.waitForTimeout(100);
    await p.click('#new-paste');
    assertTrue(await p.isVisible('#create-form'), `${how}: no question`);
  }
  await make();
  await p.evaluate(() => { navigator.clipboard.writeText = async () => {}; });
  await p.click('#share-link-copy');
  await p.waitForFunction(() => document.getElementById('share-link-copy').textContent.includes('Copié'));
  assertEq('', await leave(), 'copied with its button, one leaves freely');
  await p.close();
});

await test('a file dropped anywhere on the page is added, and never opened in its place', async () => {
  const p = await context.newPage();
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', 'avec une pièce');
  const drop = (on) => p.evaluate((selector) => {
    const data = new DataTransfer();
    data.items.add(new File(['certificat'], 'certificat.pem', { lastModified: 1 }));
    const send = (type) => {
      const ev = new DragEvent(type, { dataTransfer: data, bubbles: true, cancelable: true });
      document.querySelector(selector).dispatchEvent(ev);
      return ev.defaultPrevented;
    };
    return [send('dragover'), document.getElementById('create-form').classList.contains('dropping'), send('drop')].join();
  }, on);
  assertEq('true,true,true', await drop('h1'), 'taken from the browser');
  assertEq('certificat.pem', await p.textContent('#files .file-name'), 'and added');
  await drop('#secret');
  assertEq(1, await p.locator('#files .file-name').count(), 'once');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)');
  await drop('h1');
  await another(p);
  assertEq(0, await p.locator('#files .file-name').count(), 'nothing is added once it is sent');
  const text = await p.evaluate(() => {
    const data = new DataTransfer();
    data.setData('text/plain', 'x');
    const ev = new DragEvent('dragover', { dataTransfer: data, bubbles: true, cancelable: true });
    document.getElementById('secret').dispatchEvent(ev);
    return ev.defaultPrevented;
  });
  assertEq(false, text, 'a text dragged about is left to the browser');
  await p.close();
});

await test('a session that ends while writing costs nothing of what was written', async () => {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await own.newPage();
  await login(p);
  await p.fill('#secret', 'écrit pendant une heure');
  await p.setInputFiles('#file', { name: 'joint.txt', mimeType: 'text/plain', buffer: Buffer.from('joint') });
  await own.clearCookies();
  await p.click('#submit-btn');
  await p.waitForSelector('#sign-in-again:not(.hidden)');
  assertTrue((await p.textContent('#create-error')).includes('sont toujours là'), 'told that nothing is lost');
  const [tab] = await Promise.all([own.waitForEvent('page'), p.click('#sign-in-again a')]);
  await tab.fill('input[name="username"]', USER);
  await tab.fill('input[name="password"]', PASS);
  await Promise.all([tab.waitForURL('**/index.php*'), tab.click('button[type="submit"]')]);
  await tab.close();
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)');
  assertTrue(await p.isHidden('#sign-in-again'), 'nothing more to do');
  assertEq('écrit pendant une heure', await readSecret(context, await p.inputValue('#share-link'), { confirmBurn: true }), 'sent from the same page');
  await own.close();
});
