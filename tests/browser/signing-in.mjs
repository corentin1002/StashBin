// Signing in as people do: kept signed in, or with the password of the company, on an
// instance that tests/run.sh connects to a directory.
import { BASE, PASS, USER, assertEq, assertTrue, browser, group, readSecret, test } from './setup.mjs';

const COMPANY = process.env.STASHBIN_COMPANY_URL || 'http://127.0.0.1:8096';
const open = (storageState) => browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', storageState });

/** Signs in from the form, and says where that leads. */
async function signIn(p, at, name, password, remember = false) {
  await p.goto(`${at}/login.php`);
  await p.getByLabel('Utilisateur').fill(name);
  await p.getByLabel('Mot de passe', { exact: true }).fill(password);
  if (remember) await p.getByLabel('Rester connecté').check();
  await p.getByRole('button', { name: 'Se connecter', exact: true }).click();
  await p.waitForLoadState();
  return new URL(p.url()).pathname;
}

/** The same browser, closed and started again: only what was meant to last is left. */
async function startedAgain(context) {
  const { cookies } = await context.storageState();
  await context.close();
  return open({ cookies: cookies.filter((cookie) => cookie.expires > 0), origins: [] });
}

group('Signing in');

for (const [remember, where, what] of [[true, '/index.php', 'whoever asked to stay signed in still is'], [false, '/login.php', 'whoever did not ask has to sign in again']]) {
  await test(`once the browser was closed, ${what}`, async () => {
    const before = await open();
    assertEq('/index.php', await signIn(await before.newPage(), BASE, USER, PASS, remember), 'signed in');
    const after = await startedAgain(before);
    const p = await after.newPage();
    await p.goto(`${BASE}/index.php`);
    assertEq(where, new URL(p.url()).pathname, 'the page that opens');
    await after.close();
  });
}

await test('somebody of the company signs in with the password of the company, and creates a secret', async () => {
  const own = await open();
  const p = await own.newPage();
  await p.goto(`${COMPANY}/login.php`);
  assertTrue(await p.getByText('ceux de l’entreprise').isVisible(), 'the page says which one');
  assertEq('/login.php', await signIn(p, COMPANY, 'alice', 'not hers'), 'a wrong one');
  assertTrue(await p.getByRole('alert').isVisible(), 'and why');
  assertEq('/index.php', await signIn(p, COMPANY, 'alice', 'Alice-pass-1'), 'the right one');
  await p.locator('#secret').fill('de la part d’Alice');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)');
  assertEq('de la part d’Alice', await readSecret(own, await p.inputValue('#share-link'), { confirmBurn: true }), 'read');
  await p.dispatchEvent('#share-link', 'copy');
  await p.goto(`${COMPANY}/account.php`);
  assertEq(0, await p.locator('input[name="new"]').count(), 'her password is not changed here');
  await own.close();
});
