// Choosing between light and dark.
import { BASE, assertEq, assertTrue, browser, group, login, test } from './setup.mjs';

group('Theme');

const LIGHT = 'rgb(246, 247, 247)';
const DARK = 'rgb(17, 22, 24)';
const background = (p) => p.evaluate(() => getComputedStyle(document.body).backgroundColor);

await test('the theme changes in place, keeps what is being typed, and is remembered', async () => {
  const context = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', colorScheme: 'light' });
  const p = await context.newPage();
  await login(p);
  assertEq(LIGHT, await background(p), 'as the system says');
  await p.fill('#secret', 'à moitié écrit');

  const choose = async (theme) => {
    await p.click('#themes summary');
    await Promise.all([p.waitForResponse((r) => r.url().endsWith(`theme=${theme}`)), p.click(`#themes [data-theme="${theme}"]`)]);
  };
  await choose('dark');
  assertEq(DARK, await background(p), 'dark at once');
  assertEq('à moitié écrit', await p.inputValue('#secret'), 'the text is still there');
  assertEq('Thème, Sombre', await p.getAttribute('#themes summary', 'aria-label'), 'announced');
  assertEq('dark', await p.getAttribute('#themes [aria-current]', 'data-theme'), 'marked as the one in use');

  const other = await context.newPage();
  await other.goto(`${BASE}/secrets.php`);
  assertEq(DARK, await background(other), 'on the other pages too');
  await other.close();

  await choose('light');
  await p.emulateMedia({ colorScheme: 'dark' });
  assertEq(LIGHT, await background(p), 'light, on a system that is dark');
  await choose('auto');
  assertEq(DARK, await background(p), 'back to what the system says');
  assertEq(0, (await context.cookies()).filter((c) => c.name.endsWith('_theme')).length, 'nothing left to remember');
  await context.close();
});

await test('without a script, the theme is chosen by loading the page again', async () => {
  const context = await browser.newContext({
    ignoreHTTPSErrors: true, locale: 'fr-FR', colorScheme: 'light', javaScriptEnabled: false,
  });
  const p = await context.newPage();
  await p.goto(`${BASE}/login.php`);
  await p.click('#themes summary');
  await Promise.all([p.waitForURL('**/login.php?theme=dark'), p.click('#themes [data-theme="dark"]')]);
  await p.goto(`${BASE}/about.php`);
  assertEq(DARK, await background(p), 'kept on the next page');
  assertTrue(await p.isVisible('#themes'), 'and still offered');
  await context.close();
});
