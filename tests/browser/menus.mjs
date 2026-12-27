// The menus of the top bar.
import { BASE, assertEq, assertTrue, browser, group, login, test } from './setup.mjs';

group('Menus');

const settings = { ignoreHTTPSErrors: true, locale: 'fr-FR', colorScheme: 'light' };
const context = await browser.newContext(settings);
const desk = await context.newPage();
const opened = (p) => p.evaluate(() => [...document.querySelectorAll('details.menu[open]')].map((m) => m.id).join(', '));

await test('on the sign-in page too, menus close by pressing elsewhere and the theme changes in place', async () => {
  await desk.goto(`${BASE}/login.php`);
  await desk.fill('input[name="username"]', 'alice');
  await desk.click('#languages summary');
  await desk.click('h1');
  assertEq('', await opened(desk), 'closed');
  await desk.click('#themes summary');
  await desk.click('#themes [data-theme="dark"]');
  assertEq('alice', await desk.inputValue('input[name="username"]'), 'what was typed is still there');
});

await test('a single menu is open at a time, even without a script', async () => {
  const scriptless = await browser.newContext({ ...settings, javaScriptEnabled: false });
  const p = await scriptless.newPage();
  await p.goto(`${BASE}/login.php`);
  await p.click('#languages summary');
  await p.click('#themes summary');
  assertEq('themes', await opened(p), 'the first has closed');
  await scriptless.close();
});

await login(desk);

await test('the account menu marks the page it led to', async () => {
  for (const name of ['account', 'tokens']) {
    await desk.goto(`${BASE}/${name}.php`);
    const marked = await desk.evaluate(() => [...document.querySelectorAll('#account-menu [aria-current="page"]')].map((a) => a.pathname).join());
    assertEq(`/${name}.php`, marked, name);
  }
});

await test('an open menu shows on its button, and closes when the keyboard leaves it', async () => {
  await desk.goto(`${BASE}/about.php`);
  const button = desk.locator('#languages summary');
  const colour = () => button.evaluate((el) => getComputedStyle(el).backgroundColor);
  const closed = await colour();
  await button.focus();
  await desk.keyboard.press('Enter');
  assertTrue((await colour()) !== closed, 'its button stands out');
  await desk.keyboard.press('Tab');
  assertEq('languages', await opened(desk), 'still open on its own links');
  for (let i = await desk.locator('#languages a').count(); i > 0; i--) await desk.keyboard.press('Tab');
  assertEq('', await opened(desk), 'closed once past the last one');
});

await test('the theme icon says what it is for, in line with the words beside it', async () => {
  const middle = async (selector) => {
    const box = await desk.locator(selector).boundingBox();
    return box.y + box.height / 2;
  };
  const gap = Math.abs((await middle('#themes .contrast')) - (await middle('#languages summary span')));
  assertTrue(gap < 1, `${gap}px apart`);
  assertTrue(/^Thème, /.test(await desk.getAttribute('#themes summary', 'title')), 'named on hover');
});

await context.close();
