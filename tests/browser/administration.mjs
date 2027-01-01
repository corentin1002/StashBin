// Accounts, invitations and the health page.
import {
  BASE,
  assertEq,
  assertTrue,
  browser,
  group,
  login,
  page,
  test,
} from './setup.mjs';

group('Administration');

const office = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
const desk = await office.newPage();
await login(desk);
let invited = '';

await test('an administrator invites somebody, who chooses a password and signs in', async () => {
  await desk.goto(`${BASE}/index.php`);
  await desk.click('.tabs a[href^="admin.php"]');
  await desk.click('.subtabs a[href^="invitations.php"]');
  await desk.fill('#create-user input[name="username"]', 'browser-guest');
  await desk.click('#create-user button');
  await desk.waitForSelector('#invitation');
  invited = await desk.inputValue('#invitation-link');
  assertTrue(invited.startsWith(`${BASE}/invite.php#`), `link in the address in use: ${invited}`);

  const guest = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await guest.newPage();
  const sent = [];
  p.on('request', (req) => sent.push(req.url()));
  await p.goto(invited);
  await p.locator('#invited', { hasText: 'browser-guest' }).waitFor();
  assertEq('browser-guest', await p.inputValue('input[autocomplete="username"]'), 'the browser keeps the password under that name');
  await p.fill('input[name="new"]', 'guest password');
  await p.fill('input[name="again"]', 'something else');
  await p.click('button[type="submit"]');
  assertTrue((await p.textContent('#outcome')).includes('ne correspondent pas'), 'a mismatch is explained');
  await p.fill('input[name="new"]', 'guest password');
  await p.fill('input[name="again"]', 'guest password');
  await p.click('button[type="submit"]');
  assertTrue(/Mot de passe enregistré.*«\u00A0browser-guest\u00A0»/.test(await p.textContent('#outcome')), 'and can be corrected, and the name to sign in with is given');
  assertTrue(sent.every((url) => !url.includes(invited.split('#')[1])), 'the token never sits in a requested address');

  await p.click('a.btn');
  await p.fill('input[name="username"]', 'browser-guest');
  await p.fill('input[name="password"]', 'guest password');
  await Promise.all([p.waitForURL('**/index.php'), p.click('button[type="submit"]')]);
  assertEq(0, await p.locator('a[href^="admin.php"]').count(), 'no way to the administration');
  await guest.close();
});

await test('an invitation link that lost its token says so', async () => {
  const p = await office.newPage();
  await p.goto(`${BASE}/invite.php`);
  assertTrue((await p.textContent('[data-hash-error]')).includes('Lien incomplet'), 'explained');
  assertTrue(await p.isDisabled('button[type="submit"]'), 'nothing to submit');
  await p.close();
});

await test('an invitation already used says so before a password is chosen', async () => {
  const guest = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await guest.newPage();
  await p.goto(invited);
  await p.locator('[data-hash-error]', { hasText: 'n’est plus valable' }).waitFor();
  assertTrue(await p.isDisabled('button[type="submit"]'), 'nothing to submit');
  await guest.close();
});

const guestCard = (p) => p.locator('.account', { hasText: 'browser-guest' });

await test('naming an administrator asks first, and cancelling changes nothing', async () => {
  await desk.goto(`${BASE}/users.php`);
  await guestCard(desk).locator('.row > summary').click();
  const ask = guestCard(desk).locator('button[commandfor^="promote-"][command="show-modal"]');
  const dialog = guestCard(desk).locator('dialog[id^="promote-"]');
  assertTrue(!(await dialog.isVisible()), 'closed at first');
  await ask.click();
  assertTrue((await dialog.textContent()).includes('Nommer browser-guest administrateur\u00A0?'), 'the question names the account');
  assertEq('Annuler', await desk.evaluate(() => document.activeElement.textContent), 'Enter would cancel');
  await desk.keyboard.press('Enter');
  assertTrue(!(await dialog.isVisible()), 'cancelled');
  await ask.click();
  await desk.keyboard.press('Escape');
  assertTrue(!(await dialog.isVisible()), 'Escape cancels too');
  await desk.reload();
  assertEq(0, await guestCard(desk).locator('.badge.strong').count(), 'still an ordinary account');

  await guestCard(desk).locator('.row > summary').click();
  await ask.click();
  await dialog.locator('button[value="promote"]').click();
  await desk.waitForSelector('#notice');
  assertEq(1, await guestCard(desk).locator('.badge.strong').count(), 'an administrator once confirmed');
});

await test('deleting an account asks first', async () => {
  await desk.goto(`${BASE}/users.php`);
  await guestCard(desk).locator('.row > summary').click();
  assertTrue(!(await guestCard(desk).locator('button[value="delete"]').isVisible()), 'nothing deletes in one press');
  await guestCard(desk).locator('button[commandfor^="delete-"][command="show-modal"]').click();
  const dialog = guestCard(desk).locator('dialog[id^="delete-"]');
  assertTrue((await dialog.textContent()).includes('Supprimer le compte browser-guest\u00A0?'), 'the question names the account');
  await dialog.locator('button[value="delete"]').click();
  await desk.waitForSelector('#notice');
  assertEq(0, await guestCard(desk).count(), 'then the account is gone');
});

await test('inviting an administrator asks first, inviting anybody else does not', async () => {
  await desk.goto(`${BASE}/invitations.php`);
  await desk.fill('#create-user input[name="username"]', 'browser-chief');
  await desk.check('#create-user input[name="admin"]');
  await desk.click('#create-user button');
  const dialog = desk.locator('#confirm-admin');
  assertTrue(await dialog.isVisible(), 'asked');
  await dialog.locator('button[command="close"]').click();
  assertEq(0, await desk.locator('#notice').count(), 'nothing created');
  await desk.click('#create-user button');
  await dialog.locator('button[value="create-admin"]').click();
  await desk.waitForSelector('#invitation');
  assertEq(1, await desk.locator('.invitation', { hasText: 'browser-chief' }).count(), 'then created, and listed');
});

await test('the link is sent by email from the page that shows it', async () => {
  await desk.goto(`${BASE}/invitations.php`);
  await desk.locator('.invitation', { hasText: 'browser-chief' }).locator('button[value="invite"]').click();
  await desk.waitForSelector('#send-invitation');
  await desk.fill('#send-invitation input[name="email"]', 'chief@example.org');
  await desk.selectOption('#send-invitation select', { label: 'English' });
  await desk.click('#send-invitation button');
  // By its words: the page being left has a notice of its own.
  await desk.locator('#notice.ok', { hasText: 'envoyé à chief@example.org' }).waitFor();
  assertTrue((await desk.inputValue('#invitation-link')).includes('#'), 'and still there to copy');
});

await test('the link shown is the address this browser uses, whatever the server believes', async () => {
  await desk.route('**/invitations.php*', async (route) => {
    const res = await route.fetch();
    const body = (await res.text()).replace(/value="http[^"]*invite\.php#/, 'value="http://internal.example/invite.php#');
    await route.fulfill({ response: res, body });
  });
  await desk.goto(`${BASE}/invitations.php`);
  await desk.locator('.invitation', { hasText: 'browser-chief' }).locator('button[value="invite"]').click();
  await desk.waitForSelector('#invitation');
  // The script writes it, once the page is there.
  await desk.waitForLoadState();
  const [written, shown] = [await desk.getAttribute('#invitation-link', 'value'), await desk.inputValue('#invitation-link')];
  await desk.unroute('**/invitations.php*');
  assertTrue(written.startsWith('http://internal.example/'), 'what the server wrote');
  assertTrue(shown.startsWith(`${BASE}/invite.php#`), `what is offered: ${shown}`);
});

await test('a pending link can be cancelled', async () => {
  await desk.goto(`${BASE}/invitations.php`);
  const line = desk.locator('.invitation', { hasText: 'browser-chief' });
  await line.locator('button[value="revoke"]').click();
  await desk.waitForSelector('#notice');
  assertEq('none', await line.getAttribute('data-state'), 'no link any more');
  assertEq(0, await line.locator('button[value="revoke"]').count(), 'nothing left to cancel');
});

await test('the confirmation works in a browser that only knows dialogs by script, or runs none', async () => {
  const state = await office.storageState();
  const open = async (options, prepare) => {
    const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', storageState: state, ...options });
    const p = await own.newPage();
    if (prepare) await p.addInitScript(prepare);
    await p.goto(`${BASE}/users.php`);
    const card = p.locator('.account', { hasText: 'browser-chief' });
    await card.locator('.row > summary').click();
    await card.locator('button[commandfor^="delete-"][command="show-modal"]').click();
    const dialog = card.locator('dialog[id^="delete-"]');
    assertTrue(await dialog.isVisible(), 'asked');
    await dialog.locator('button[command="close"]').click();
    assertTrue(!(await dialog.isVisible()), 'and cancelled');
    return { own, p, card, dialog };
  };
  // An older browser: the attributes mean nothing to it.
  await (await open({}, () => {
    delete HTMLButtonElement.prototype.command;
    document.addEventListener('click', (ev) => {
      if (ev.target.closest('[commandfor]')) ev.preventDefault();
    }, true);
  })).own.close();
  const { own, p, card, dialog } = await open({ javaScriptEnabled: false });
  await card.locator('button[commandfor^="delete-"][command="show-modal"]').click();
  await dialog.locator('button[value="delete"]').click();
  await p.waitForSelector('#notice');
  assertEq(0, await card.count(), 'deleted without a script');
  await own.close();
});

await test('the health page suggests cron, with a line to copy', async () => {
  await desk.goto(`${BASE}/admin.php`);
  assertEq('warn', await desk.getAttribute('[data-check="cron"]', 'data-level'), 'cron is suggested');
  assertTrue((await desk.textContent('#cron-line')).includes('/bin/purge.php'), 'the line is there');
  assertEq('ok', await desk.getAttribute('[data-check="https"]', 'data-level'), 'and what works is said to');
});

await test('the administration fits a phone', async () => {
  await desk.setViewportSize({ width: 360, height: 740 });
  for (const path of ['admin.php', 'users.php', 'invitations.php', 'account.php']) {
    await desk.goto(`${BASE}/${path}`);
    const over = await desk.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    assertTrue(over <= 0, `${path} overflows by ${over}px`);
  }
});

await test('anyone creates a token for a program from their menu, copies it once, and revokes it', async () => {
  await desk.goto(`${BASE}/index.php`);
  await desk.click('#account-menu summary');
  await desk.click('#account-menu a[href^="tokens.php"]');
  await desk.fill('#create-token input[name="name"]', 'Nightly backup');
  await desk.fill('#create-token input[name="expires"]', '2099-12-31');
  await desk.click('#create-token button');
  assertTrue(/^stash_[\w-]{43}$/.test(await desk.inputValue('#token')), 'the token, whole');
  assertEq(0, await desk.locator('#languages').count(), 'no menu that would reload the page and lose it');
  const over = await desk.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  assertTrue(over <= 0, `fits a phone, ${over}px too wide`);
  await desk.reload();
  assertEq(0, await desk.locator('#token').count(), 'shown once');

  const entry = desk.locator('.token', { hasText: 'Nightly backup' });
  assertTrue(/Expire le .*2099|Expire le .*2100/.test(await entry.textContent()), 'with its expiry');
  await entry.locator('button').click();
  await desk.click('dialog[open] button[command="close"]');
  assertEq(1, await entry.count(), 'cancelling keeps it');
  await entry.locator('button').click();
  await desk.click('dialog[open] button[value="revoke"]');
  await desk.waitForSelector('#notice');
  assertEq(0, await entry.count(), 'revoked');
});

await office.close();
