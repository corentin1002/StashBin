// The about page, and installing StashBin as an application.
import {
  BASE,
  assertEq,
  assertTrue,
  browser,
  chromiumTest,
  group,
  page,
  test,
} from './setup.mjs';

group('About, and installation');

const visitor = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });

await test('whoever is about to send a secret finds advice, without losing what they typed', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.fill('#secret', 'à moitié écrit');
  const [advice] = await Promise.all([page.context().waitForEvent('page'), page.getByRole('link', { name: 'Conseils d’utilisation' }).click()]);
  await advice.waitForLoadState();
  assertTrue(await advice.getByRole('heading', { name: 'Bien s’en servir' }).isVisible(), 'the advice');
  assertEq(5, await advice.locator('#advice li').count(), 'every line of it');
  await advice.close();
  assertEq('à moitié écrit', await page.inputValue('#secret'), 'the text is still there');
  await page.fill('#secret', '');
});

await test('any visitor finds the purpose, the licence and the source code from any page', async () => {
  const p = await visitor.newPage();
  await p.goto(`${BASE}/view.php?id=${'a'.repeat(16)}#${'k'.repeat(43)}`);
  // Beside the page: a secret on display may be there only once.
  const [about] = await Promise.all([visitor.waitForEvent('page'), p.click('footer a')]);
  await about.waitForLoadState();
  assertTrue(about.url().includes('/about.php'), `got ${about.url()}`);
  const text = await about.textContent('main');
  for (const word of ['par un simple lien', 'licence MIT', 'GitHub']) assertTrue(text.includes(word), word);
  assertEq(1, await about.locator('a[href="https://github.com/corentin1002/StashBin"]').count(), 'link to the project');
  assertEq(1, await about.locator('a[href$="/security/policy"]').count(), 'and a private way to report a flaw');
  await about.close();
  await p.close();
});

await chromiumTest('the browser itself finds nothing that prevents installing', async () => {
  const p = await visitor.newPage();
  await p.goto(`${BASE}/login.php`);
  const devtools = await visitor.newCDPSession(p);
  const { errors, data } = await devtools.send('Page.getAppManifest');
  assertEq(0, errors.length, `manifest read without a complaint (${JSON.stringify(errors)})`);
  assertEq('fr', JSON.parse(data).lang, 'in the language of the page');
  assertTrue(!('share_target' in JSON.parse(data)), 'nothing can be shared to it: that would send the text in the clear');
  assertEq(0, await p.evaluate(async () => (await navigator.serviceWorker.getRegistrations()).length), 'and no worker could keep a secret');
  const { installabilityErrors } = await devtools.send('Page.getInstallabilityErrors');
  // A private window, which is what a test context is, never installs.
  const reasons = installabilityErrors.map((e) => e.errorId).filter((id) => id !== 'in-incognito');
  assertEq('', reasons.join(', '), 'installable');
  await p.close();
});

await test('every icon announced exists, at the size announced', async () => {
  const p = await visitor.newPage();
  await p.goto(`${BASE}/login.php`);
  const wrong = await p.evaluate(async () => {
    const manifest = await (await fetch('manifest.php')).json();
    const icons = [...manifest.icons, { src: document.querySelector('link[rel="apple-touch-icon"]').href, sizes: '180x180' }];
    const seen = await Promise.all(icons.map(async ({ src, sizes }) => {
      const image = new Image();
      image.src = src;
      await image.decode();
      return `${image.naturalWidth}x${image.naturalHeight}` === sizes ? null : src;
    }));
    return seen.filter(Boolean);
  });
  assertEq('', wrong.join(', '), 'icons that are not what they say');
  await p.close();
});

await test('the pages offer to install only when the browser does, and once per offer', async () => {
  for (const path of ['/about.php', '/index.php']) {
    await page.goto(`${BASE}${path}`);
    const button = page.locator('main [data-install], #account-menu [data-install]').last();
    if (path === '/index.php') await page.click('#account-menu summary');
    assertTrue(await button.isHidden(), `${path}: nothing offered at first`);
    await page.evaluate(() => {
      const offer = new Event('beforeinstallprompt', { cancelable: true });
      offer.prompt = () => { window.prompted = (window.prompted || 0) + 1; };
      window.dispatchEvent(offer);
    });
    await button.click();
    assertEq(1, await page.evaluate(() => window.prompted), `${path}: the browser's own dialog is opened`);
    assertTrue(await button.isHidden(), `${path}: and the button goes`);
  }
});

await visitor.close();
