// What happens to a secret on its author's side, before and after it is sent.
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright';
import {
  BASE, assertEq, assertTrue, chromiumTest, context, createSecret, group, login, page, readSecret, test,
} from './setup.mjs';

group('Writing a secret');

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
