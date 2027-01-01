// Creating, reading and deleting a secret, end to end.
import { readFileSync } from 'node:fs';
import {
  BASE,
  ENGINE,
  assertEq,
  assertTrue,
  browser,
  context,
  createSecret,
  dateValue,
  group,
  login,
  page,
  readSecret,
  statusSays,
  test,
  timeValue,
} from './setup.mjs';

group('Full journey in the browser');

await test('creating then reading a secret returns the original text', async () => {
  const text = 'The server must never see this sentence — 🔐';
  const { share } = await createSecret(page, { text });
  assertTrue(share.includes('#'), `the link carries the key in its fragment: ${share}`);
  assertEq(text, await readSecret(context, share), 'decrypted text identical');
});

await test('neither the key, the password nor the text is ever sent to the server', async () => {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const sent = [];
  own.on('request', (req) => sent.push(`${req.url()}\n${JSON.stringify(req.headers())}\n${req.postData() ?? ''}`));
  const p = await own.newPage();
  await login(p);
  const { share } = await createSecret(p, { text: 'sentence-to-look-for', password: 'password-to-look-for' });
  assertEq('sentence-to-look-for', await readSecret(own, share, { password: 'password-to-look-for' }), 'created and read');
  await own.close();

  const key = share.split('#')[1];
  assertTrue(key.length > 30, 'the key is in the fragment');
  assertTrue(sent.some((r) => r.includes('"ct"')), 'the ciphertext was seen leaving');
  for (const [what, secret] of [['key', key], ['password', 'password-to-look-for'], ['text', 'sentence-to-look-for']]) {
    assertEq(0, sent.filter((r) => r.includes(secret)).length, `requests carrying the ${what}`);
  }
});

await test('a password-protected secret demands that password', async () => {
  const text = 'doubly protected';
  const { share } = await createSecret(page, { text, password: 'secret phrase' });

  const p = await context.newPage();
  await p.goto(share);
  await p.waitForSelector('#password-prompt:not(.hidden)', { timeout: 20000 });
  assertTrue(await p.isHidden('#content'), 'the content stays hidden while the password is missing');
  await p.close();

  assertEq(text, await readSecret(context, share, { password: 'secret phrase' }), 'correct password');
});

await test('a wrong password shows an error without revealing the secret', async () => {
  const { share } = await createSecret(page, { text: 'unreachable', password: 'the right one' });
  const p = await context.newPage();
  await p.goto(share);
  await p.waitForSelector('#password-prompt:not(.hidden)', { timeout: 20000 });
  await p.fill('#paste-password', 'the wrong one');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#decrypt-error:not(.hidden)', { timeout: 20000 });
  assertTrue(await p.isHidden('#content'), 'the secret stays hidden');
  assertTrue((await p.textContent('#decrypt-error')).startsWith('Mot de passe incorrect.'), 'message shown');
  await p.close();
});

await test('the reader sees the password they type, and a space or an accent from another system does not matter', async () => {
  // "é" as one character, or as an "e" and an accent: macOS and Windows differ.
  const [composed, apart] = ['clé\u0301'.normalize('NFC'), 'clé\u0301'.normalize('NFD')];
  for (const [chosen, typed] of [['Hqv7Pn3dKt', ' Hqv7Pn3dKt\n'.trimEnd() + ' '], [composed, apart], [apart, `${composed} `], [' spaces kept ', ' spaces kept ']]) {
    const { share } = await createSecret(page, { text: 'ouvert', password: chosen });
    assertEq('ouvert', await readSecret(context, share, { password: typed }), JSON.stringify(typed));
  }
  const { share } = await createSecret(page, { text: 'fermé', password: 'Hqv7Pn3dKt' });
  const p = await context.newPage();
  await p.goto(share);
  const field = p.getByRole('textbox', { name: 'Mot de passe', exact: true });
  await field.fill('hqv7Pn3dKt');
  await p.getByRole('button', { name: 'Afficher Mot de passe', exact: true }).click();
  assertEq('text', await field.getAttribute('type'), 'shown by its eye');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#decrypt-error:not(.hidden)');
  assertTrue(await p.isHidden('#content'), 'but a capital does');
  await p.close();
});

await test('the password chosen at creation can be shown, then hidden again', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.fill('#password', 'la phrase entière');
  const toggle = page.locator('button.reveal[data-reveal="password"]');

  assertTrue(await page.isVisible('.reveal .icon-show'), 'the eye is offered, not the struck-out one');

  await toggle.click();
  assertEq('text', await page.getAttribute('#password', 'type'), 'the field shows what was typed');
  assertEq('true', await toggle.getAttribute('aria-pressed'), 'the button announces that state');
  assertEq('Masquer', await toggle.getAttribute('aria-label'), 'and offers to hide it again');
  assertTrue(await page.isVisible('.reveal .icon-hide'), 'the struck-out eye takes over');
  assertTrue(await page.isHidden('.reveal .icon-show'), 'one glyph at a time');

  await toggle.click();
  assertEq('password', await page.getAttribute('#password', 'type'), 'masked again');
  assertEq('false', await toggle.getAttribute('aria-pressed'), 'the button follows');
  assertEq('Afficher', await toggle.getAttribute('aria-label'), 'first name back');
  assertTrue(await page.isVisible('.reveal .icon-show'), 'and the first glyph with it');
  assertEq('la phrase entière', await page.inputValue('#password'), 'the value never moved');
});

await test('the next secret starts with its password empty and masked', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.fill('#secret', 'un premier secret');
  await page.fill('#password', 'révélé');
  const toggle = page.locator('button.reveal[data-reveal="password"]');
  await toggle.click();
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });

  await page.click('#new-paste');
  assertEq('', await page.inputValue('#secret'), 'text cleared');
  assertEq('', await page.inputValue('#password'), 'password cleared');
  assertEq('password', await page.getAttribute('#password', 'type'), 'and hidden again');
  assertEq('Afficher', await toggle.getAttribute('aria-label'), 'the button says so too');
  assertTrue(await page.isVisible('.reveal .icon-show'), 'and shows it');
});

await test('a link without a fragment reports the missing key', async () => {
  const { share } = await createSecret(page, { text: 'no key' });
  const p = await context.newPage();
  await p.goto(share.split('#')[0]);
  await statusSays(p, 'il en manque une partie');
  await p.close();
});

// ---------------------------------------------------------------------------
group('Burn after reading, seen from the browser');

await test('a confirmation screen precedes consuming the secret', async () => {
  const { share } = await createSecret(page, { text: 'single use', burn: true });
  const p = await context.newPage();
  await p.goto(share);
  await p.waitForSelector('#burn-confirm:not(.hidden)', { timeout: 20000 });
  assertTrue(await p.isHidden('#content'), 'the secret is not revealed yet');
  await p.close();

  // The secret must therefore still be readable after merely opening the page.
  assertEq('single use', await readSecret(context, share, { confirmBurn: true }), 'revealed after confirmation');
});

await test('a reload does not lose a secret that can no longer be read again', async () => {
  const { share } = await createSecret(page, { text: 'only copy', burn: true });
  const p = await context.newPage();
  await p.goto(share);
  await p.click('#reveal-btn');
  await p.waitForSelector('#content:not(.hidden)');
  let asked = 0;
  p.on('dialog', (d) => { asked += 1; d.dismiss(); });
  await p.evaluate(() => setTimeout(() => location.reload(), 0));
  await p.waitForTimeout(500);
  assertEq(1, asked, 'the browser asks first');
  assertEq('only copy', await p.textContent('#secret-text'), 'and the text is still there');
  await p.close();
});

await test('a secret with two reads says so before each, and is gone after the second', async () => {
  const { share } = await createSecret(page, { text: 'for the two of you', reads: 2 });
  const visit = async () => {
    const p = await context.newPage();
    await p.goto(share);
    await p.waitForSelector('#burn-confirm:not(.hidden)');
    return p;
  };
  const first = await visit();
  assertTrue(await first.isHidden('#content'), 'nothing is read by opening the link');
  assertTrue((await first.textContent('#limited-warning')).includes('encore être lu 2 fois'), 'how many are left');
  assertTrue(await first.isHidden('#burn-warning'), 'without announcing a destruction yet');
  await first.click('#reveal-btn');
  await first.waitForSelector('#content:not(.hidden)');
  assertEq('for the two of you', await first.textContent('#secret-text'), 'the first reader');
  assertTrue((await first.textContent('#left-notice')).includes('encore être lu une fois'), 'told that one is left');
  assertTrue(await first.isHidden('#burned-notice'), 'and that nothing is destroyed');
  await first.close();

  const second = await visit();
  assertTrue(await second.isVisible('#burn-warning'), 'the last one is warned like for a single use');
  assertTrue(await second.isHidden('#limited-warning'), 'and only like that');
  await second.click('#reveal-btn');
  await second.waitForSelector('#content:not(.hidden)');
  assertTrue(await second.isVisible('#burned-notice') && await second.isHidden('#left-notice'), 'the only copy left');
  await second.close({ runBeforeUnload: false });

  const third = await context.newPage();
  await third.goto(share);
  await statusSays(third, 'n’existe pas ou plus');
  await third.close();
});

await test('the number of reads explains itself, and does not follow into the next secret', async () => {
  await page.goto(`${BASE}/index.php`);
  assertTrue(await page.isHidden('#reads-help'), 'nothing to explain without a limit');
  await page.fill('#secret', 'x');
  await page.selectOption('#reads', '5');
  assertTrue(await page.isVisible('#reads-help'), 'explained once there is one');
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  await page.click('#new-paste');
  assertEq('', await page.inputValue('#reads'), 'no limit again');
  assertTrue(await page.isHidden('#reads-help'), 'nor its explanation');
});

await test('any number of reads from 1 to 100 can be typed', async () => {
  const left = async (reads) => {
    const { share } = await createSecret(page, { text: 'compté', reads });
    const id = new URL(share).searchParams.get('id');
    return page.evaluate(async (i) => JSON.stringify(await (await fetch(`api.php?id=${i}&meta=1`)).json()), id);
  };
  assertEq('{"burn":false,"pwd":false,"left":37}', await left(37), 'as typed');
  assertEq('{"burn":false,"pwd":false,"left":100}', await left(100), 'up to the last one');

  await page.goto(`${BASE}/index.php`);
  assertTrue(await page.isHidden('#reads-custom'), 'not there until it is asked for');
  await page.fill('#secret', 'x');
  await page.selectOption('#reads', 'custom');
  assertTrue(await page.isVisible('#reads-custom') && await page.isVisible('#reads-help'), 'then it is, explained');
  for (const wrong of ['', '0', '101', '2.5']) {
    await page.fill('#reads-custom', wrong);
    await page.click('#submit-btn');
    assertTrue(!await page.evaluate(() => document.getElementById('reads-custom').validity.valid), `refused: "${wrong}"`);
    assertTrue(await page.isVisible('#create-form'), 'nothing is sent');
  }
  // A browser that would let it through still gets an answer.
  await page.evaluate(() => { document.getElementById('create-form').noValidate = true; });
  await page.click('#submit-btn');
  await page.waitForFunction(() => document.getElementById('create-error').textContent.includes('de 1 à 100'));
  await page.evaluate(() => { document.getElementById('create-form').noValidate = false; });

  await page.selectOption('#reads', '1');
  assertTrue(await page.isHidden('#reads-custom'), 'gone with another choice');
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  await page.click('#new-paste');
  await page.selectOption('#reads', 'custom');
  assertEq('', await page.inputValue('#reads-custom'), 'and what was typed there does not come back');
});

await test('the lifetime picked in the form is the one the secret gets', async () => {
  for (const [expire, hours] of [['1h', 1], ['1d', 24]]) {
    const { share } = await createSecret(page, { text: 'durée', expire });
    await page.goto(`${BASE}/secrets.php`);
    const end = await page.locator('article.secret').filter({ hasText: new URL(share).searchParams.get('id') })
      .locator('.facts time').nth(1).getAttribute('datetime');
    const off = Math.abs(new Date(end).getTime() - Date.now() - hours * 3600000);
    assertTrue(off < 60000, `${expire}: ${end}`);
  }
});

await test('when the server cannot be reached, the text stays and can be sent again', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.fill('#secret', 'à ne pas perdre');
  const says = (words) => page.waitForFunction((w) => document.getElementById('create-error').textContent.includes(w), words);
  await context.setOffline(true);
  await page.click('#submit-btn');
  await says('Vérifiez votre connexion');
  await context.setOffline(false);
  for (const [answer, words] of [
    [{ status: 502, contentType: 'text/html', body: '<html>Bad Gateway' }, 'Vérifiez votre connexion'],
    [{ status: 401, contentType: 'application/json', body: '{"code":"unauthorized","error":"x"}' }, 'Copiez votre texte'],
    [{ status: 403, contentType: 'application/json', body: '{"code":"bad_csrf","error":"x"}' }, 'Copiez votre texte'],
  ]) {
    await page.route('**/api.php', (route) => route.fulfill(answer));
    await page.evaluate(() => { document.getElementById('create-error').textContent = ''; });
    await page.click('#submit-btn');
    await says(words);
    await page.unroute('**/api.php');
  }
  assertEq('à ne pas perdre', await page.inputValue('#secret'), 'the text is still there');
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
});

/** Lets requests through to the server, and loses the first answers it gives. */
async function loseAnswers(p, count) {
  const seen = [];
  await p.route('**/api.php', async (route) => {
    const answer = await route.fetch();
    seen.push({ body: route.request().postDataJSON(), status: answer.status(), said: await answer.json() });
    if (seen.length <= count) await route.abort();
    else await route.fulfill({ response: answer });
  });
  return seen;
}

await test('a secret whose link was lost on its way is found again, not created twice', async () => {
  for (const [lost, files] of [[1, []], [2, []], [2, [{ name: 'a.bin', mimeType: '', buffer: Buffer.from([1, 2, 3]) }]]]) {
    const p = await context.newPage();
    const seen = await loseAnswers(p, lost);
    await p.goto(`${BASE}/index.php`);
    await p.fill('#secret', `lost ${lost}`);
    await p.fill('#password', 'kept');
    await p.setInputFiles('#file', files);
    await p.selectOption('#reads', '1');
    await p.click('#submit-btn');
    if (lost === 2) {
      // The page tried again by itself; now the person does.
      await p.waitForSelector('#create-error:not(.hidden)');
      await p.click('#submit-btn');
    }
    await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
    assertEq(lost + 1, seen.length, 'requests sent');
    assertEq(1, new Set(seen.map(({ said }) => said.id)).size, 'one secret');
    assertEq(1, new Set(seen.map(({ body }) => JSON.stringify(body))).size, 'the very same request');
    const link = await p.inputValue('#share-link');
    assertEq('kept', await p.inputValue('#password-used'), 'its password is given all the same');
    assertEq(`lost ${lost}`, await readSecret(context, link, { password: 'kept', confirmBurn: true }), 'and the link opens it');
    await p.close();
  }
});

await test('the password given with the link is the one that locked the secret', async () => {
  const p = await context.newPage();
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  await p.route('**/api.php', async (route) => { await held; await route.continue(); });
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', 'locked');
  await p.fill('#password', 'the first one');
  await Promise.all([p.waitForRequest('**/api.php'), p.click('#submit-btn')]);
  // As in a browser where the form can still be changed meanwhile.
  await p.evaluate(() => { document.getElementById('password').value = 'typed too late'; });
  release();
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq('the first one', await p.inputValue('#password-used'), 'not what the field holds now');
  assertEq('locked', await readSecret(context, await p.inputValue('#share-link'), { password: 'the first one' }), 'it opens the secret');
  await p.close();
});

await test('what was changed after a lost answer is another secret, and so is the next one', async () => {
  const p = await context.newPage();
  const seen = await loseAnswers(p, 2);
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', 'first words');
  await p.click('#submit-btn');
  await p.waitForSelector('#create-error:not(.hidden)');
  await p.selectOption('#reads', '1');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq(1, seen[2].said.max_reads, 'the limit asked for in the end');
  assertTrue(seen[2].said.id !== seen[0].said.id, 'not the first one, which had none');
  await p.click('#new-paste');
  await p.fill('#secret', 'first words');
  await p.selectOption('#reads', '1');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertTrue(seen[3].said.id !== seen[2].said.id, 'the same words again are a new secret');
  await p.close();
});

await test('a password or a file changed after a lost answer goes with what is sent next', async () => {
  const file = (byte) => ({ name: 'a.bin', mimeType: '', buffer: Buffer.from([byte]) });
  const p = await context.newPage();
  const seen = await loseAnswers(p, 4);
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', 'same words');
  await p.setInputFiles('#file', file(1));
  const fails = async () => {
    await p.evaluate(() => document.getElementById('create-error').classList.add('hidden'));
    await p.click('#submit-btn');
    await p.waitForSelector('#create-error:not(.hidden)');
  };
  await fails();
  await p.fill('#password', 'added since');
  await fails();
  // Same name, same size: only its content tells it from the first.
  await p.click('.file-remove');
  await p.setInputFiles('#file', file(2));
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq('0,0,1,1,1', seen.map(({ body }) => body.payload.pwd).join(), 'the password');
  assertEq(3, new Set(seen.map(({ said }) => said.id)).size, 'a secret for each content');

  const reader = await context.newPage();
  await reader.goto(await p.inputValue('#share-link'));
  await reader.fill('#paste-password', 'added since');
  await reader.click('#password-form button[type="submit"]');
  await reader.waitForSelector('#content:not(.hidden)');
  const [saved] = await Promise.all([reader.waitForEvent('download'), reader.click('.file-save')]);
  assertEq('02', readFileSync(await saved.path()).toString('hex'), 'the file');
  await reader.close();
  await p.close();
});

await test('sending again a secret deleted in the meantime says so, then creates another', async () => {
  const p = await context.newPage();
  const seen = await loseAnswers(p, 2);
  await p.goto(`${BASE}/index.php`);
  await p.fill('#secret', 'deleted meanwhile');
  await p.click('#submit-btn');
  await p.waitForSelector('#create-error:not(.hidden)');
  const { id, delete_token: deletion } = seen[0].said;
  const other = await context.newPage();
  await other.goto(`${BASE}/delete.php?id=${id}#${deletion}`);
  await other.click('#delete-btn');
  await other.waitForSelector('#delete-outcome');
  await other.close();
  await p.click('#submit-btn');
  // Its words, whatever their language: WebKit does not pass it on to route.fetch().
  await p.waitForFunction(() => !document.getElementById('submit-btn').disabled);
  assertEq('409 key_reused', `${seen[2]?.status} ${seen[2]?.said.code}`, 'refused');
  assertTrue((await p.textContent('#create-error')).includes(seen[2].said.error), 'and the page says why');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq('deleted meanwhile', await readSecret(context, await p.inputValue('#share-link')), 'a new one');
  await p.close();
});

await test('on a slow network, sending before the page is ready does not lose the text', async () => {
  const p = await context.newPage();
  let deliver;
  const late = new Promise((resolve) => { deliver = resolve; });
  await p.route('**/assets/js/create.js*', async (route) => {
    await late;
    await route.continue();
  });
  await p.goto(`${BASE}/index.php`, { waitUntil: 'commit' });
  await p.fill('#secret', 'typed early');
  await p.focus('#password');
  await p.keyboard.press('Enter');
  await p.click('#submit-btn', { force: true, noWaitAfter: true });
  deliver();
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq('typed early', await readSecret(context, await p.inputValue('#share-link')), 'what was typed was sent');
  await p.close();
});

await test('leaving with a text not yet sent asks first, and only then', async () => {
  const p = await context.newPage();
  const asked = [];
  p.on('dialog', (dialog) => { asked.push(dialog.type()); dialog.accept(); });
  await p.goto(`${BASE}/index.php`);
  await p.click('#secret');
  await p.reload();
  assertEq(0, asked.length, 'nothing to lose');
  await p.locator('#secret').pressSequentially('half written');
  await p.reload();
  assertEq('beforeunload', asked.join(), 'the browser asks');
  await p.locator('#secret').pressSequentially('sent');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)');
  await p.reload();
  assertEq(1, asked.length, 'not once it is sent');
  await p.close();
});

await test('a single-use secret asks for its password before it is destroyed, and survives a lost connection', async () => {
  const { share } = await createSecret(page, { text: 'deux clés', password: 'sésame', burn: true });
  const open = async () => {
    const p = await context.newPage();
    await p.goto(share);
    await p.waitForSelector('#password-prompt:not(.hidden)');
    return p;
  };
  const without = await open();
  assertTrue(await without.isVisible('#burn-warning'), 'with what will happen');
  assertTrue(await without.isHidden('#reveal-btn'), 'and no button to do it without the password');
  await without.click('#password-form button[type="submit"]');
  await without.close();

  const p = await open();
  await p.fill('#paste-password', 'sesame');
  await context.setOffline(true);
  await p.keyboard.press('Enter');
  await statusSays(p, 'n’est pas perdu');
  assertTrue(await p.isVisible('#burn-warning') && await p.inputValue('#paste-password') === 'sesame', 'nothing to start over');
  await context.setOffline(false);
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#decrypt-error:not(.hidden)');
  assertTrue(await p.isHidden('#burn-warning'), 'it has now happened');
  await p.keyboard.type('sésame');
  assertEq('sésame', await p.inputValue('#paste-password'), 'the keyboard is back in the field, over the wrong one');
  await p.keyboard.press('Enter');
  await p.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  assertEq('deux clés', await p.textContent('#secret-text'), 'read');
  await p.close();

  const plain = await createSecret(page, { text: 'sans', password: 'x' });
  const q = await context.newPage();
  await q.goto(plain.share);
  await q.waitForSelector('#password-prompt:not(.hidden)');
  assertEq('paste-password', await q.evaluate(() => document.activeElement.id), 'ready to type when there is nothing to read first');
  await q.close();
});

await test('what appears is announced to a screen reader, and fields are named without their buttons', async () => {
  const role = (p, id) => p.getAttribute(`#${id}`, 'role');
  await page.goto(`${BASE}/index.php`);
  assertEq('alert', await role(page, 'create-error'), 'a failed creation');
  assertEq(1, await page.getByRole('textbox', { name: 'Mot de passe (optionnel)', exact: true }).count(), 'the password field');
  assertEq(1, await page.getByRole('textbox', { name: 'Lien de partage', exact: true, includeHidden: true }).count(), 'the link to share');
  await page.goto(`${BASE}/view.php`);
  assertEq('status', await role(page, 'status'), 'the state of a reading');
  assertEq('alert', await role(page, 'decrypt-error'), 'a wrong password');
  await page.goto(`${BASE}/delete.php?id=${'a'.repeat(16)}`);
  assertEq('alert', await role(page, 'delete-error'), 'an incomplete deletion link');
});

await test('a link whose key is another one says what to do', async () => {
  const { share } = await createSecret(page, { text: 'autre clé' });
  const p = await context.newPage();
  await p.goto(`${share.split('#')[0]}#${'k'.repeat(43)}`);
  await statusSays(p, 'ne correspond pas au secret');
  await p.close();
});

await test('a deletion link damaged on its way is refused by name, not in silence', async () => {
  const { remove } = await createSecret(page, { text: 'lien abîmé' });
  await page.goto(`${remove}x`);
  await page.click('#delete-btn');
  await page.waitForSelector('#delete-outcome');
  assertTrue(!(await page.textContent('#delete-outcome')).includes('Secret supprimé'), 'nothing deleted');
});

await test('a damaged link never costs a single-use secret its only read', async () => {
  // Fetching is what destroys the secret: a key no decryption could ever use
  // has to be turned away before that, not after.
  const { share } = await createSecret(page, { text: 'rescapé', burn: true });
  for (const [what, damaged] of [
    ['cut short', share.slice(0, -3)],
    ['followed by more of the same', `${share}x`],
    ['with a foreign character', `${share.slice(0, -1)}%`],
  ]) {
    const p = await context.newPage();
    await p.goto(damaged);
    await p.waitForFunction(() => document.getElementById('status').textContent.includes('Lien abîmé'), null, { timeout: 5000 });
    assertTrue(await p.isHidden('#burn-confirm'), `${what}: no button to destroy it with`);
    await p.close();
  }
  // One letter for another: still a key, and only the server can tell it is not this one.
  const p = await context.newPage();
  await p.goto(share.slice(0, -5) + (share.at(-5) === 'A' ? 'B' : 'A') + share.slice(-4));
  await statusSays(p, 'ne correspond pas au secret');
  assertTrue(await p.isHidden('#burn-confirm'), 'one letter for another: no button either');
  await p.close();
  assertEq('rescapé', await readSecret(context, share, { confirmBurn: true }), 'the exact link still works');
});

await test('the server never receives the key, only a proof that one holds the link', async () => {
  const p = await context.newPage();
  const sent = [];
  p.on('request', (req) => sent.push(req.url() + JSON.stringify(req.headers()) + (req.postData() ?? '')));
  const { share } = await createSecret(p, { text: 'la clé reste ici' });
  const key = share.split('#')[1];
  await p.goto('about:blank');
  await p.goto(share);
  await p.waitForSelector('#content:not(.hidden)');
  const all = sent.map((one) => one.replaceAll(`#${key}`, '')).join('\n');
  assertTrue(all.includes('link_proof') && all.includes('x-link-proof'), 'the proof goes both ways');
  assertTrue(!all.includes(key), 'the key does not');
  await p.close();
});

await test('the right link pasted over a damaged one opens, and nothing already shown is lost', async () => {
  const { share, remove } = await createSecret(page, { text: 'recollé', burn: true });
  const p = await context.newPage();
  await p.goto(share.slice(0, -3));
  await statusSays(p, 'Lien abîmé');
  await p.goto(share);
  await p.click('#reveal-btn');
  await p.waitForSelector('#content:not(.hidden)');
  await p.evaluate(() => { window.location.hash = 'elsewhere'; });
  await p.waitForTimeout(500);
  assertEq('recollé', await p.textContent('#secret-text'), 'the only copy stays');
  await p.close({ runBeforeUnload: false });

  const q = await context.newPage();
  await q.goto(remove.split('#')[0]);
  await q.waitForSelector('#delete-error:not(.hidden)');
  await q.goto(remove);
  await q.waitForSelector('#delete-btn:enabled');
  await q.close();
});

await test('what a sentence leaves behind a link does not spoil it', async () => {
  const { share, remove } = await createSecret(page, { text: 'au milieu d’une phrase' });
  for (const after of ['.', ')', '>', ',', '%20', '&utm_source=x', '»']) {
    assertEq('au milieu d’une phrase', await readSecret(context, share + after), after);
  }
  await page.goto(`${remove}).`);
  await page.click('#delete-btn');
  await page.waitForSelector('#delete-outcome');
  assertTrue((await page.textContent('#delete-outcome')).includes('Secret supprimé'), 'the deletion link as well');
});

await test('a browser without cryptography never consumes the secret either', async () => {
  // What a page served over plain HTTP gets: no crypto.subtle at all.
  const { share } = await createSecret(page, { text: 'toujours là', burn: true });
  const bare = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  await bare.addInitScript(() => Object.defineProperty(crypto, 'subtle', { value: undefined }));
  const p = await bare.newPage();
  await p.goto(share);
  await p.waitForFunction(() => document.getElementById('status').textContent.includes('HTTPS'), null, { timeout: 5000 });
  assertTrue(await p.isHidden('#burn-confirm'), 'nothing to click');

  await login(p);
  await p.fill('#secret', 'x');
  await p.click('#submit-btn');
  await p.waitForSelector('#create-error:not(.hidden)', { timeout: 5000 });
  assertTrue((await p.textContent('#create-error')).includes('HTTPS'), 'creation names the reason too');
  await bare.close();

  assertEq('toujours là', await readSecret(context, share, { confirmBurn: true }), 'the secret survived');
});

await test('after confirmation, the secret is no longer reachable', async () => {
  const { share } = await createSecret(page, { text: 'volatile', burn: true });
  assertEq('volatile', await readSecret(context, share, { confirmBurn: true }), 'first read');

  const p = await context.newPage();
  await p.goto(share);
  await statusSays(p, 'n’existe pas ou plus');
  await p.close();
});

await test('a single-use secret with a password warns that this is the only chance, then that it is gone', async () => {
  const { share } = await createSecret(page, { text: 'both at once', password: 'phrase', burn: true });
  const p = await context.newPage();
  await p.goto(share);
  await p.fill('#paste-password', 'wrong');
  await p.click('#password-form button[type="submit"]');
  await statusSays(p, 'Ne fermez pas cette page');
  assertTrue(await p.isVisible('#status'), 'shown beside the password field');
  await p.fill('#paste-password', 'phrase');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  assertTrue(await p.isVisible('#burned-notice'), 'said to have been destroyed');
  assertEq('both at once', await p.textContent('#secret-text'), 'and decrypted');
  await p.close();
});

// ---------------------------------------------------------------------------
group('Copying, and where the keyboard goes');

await test('each copy button copies what it stands beside', async () => {
  // Without a screen, Chromium asks; the others do not know the word.
  const permissions = ENGINE === 'chromium' ? ['clipboard-read', 'clipboard-write'] : [];
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', permissions });
  const p = await own.newPage();
  await login(p);
  // Pasted, as somebody would: not every browser lets a script read it.
  const desk = await own.newPage();
  await desk.goto(`${BASE}/index.php`);
  const copied = async () => {
    await desk.fill('#secret', '');
    await desk.focus('#secret');
    await desk.keyboard.press('Control+V');
    await desk.waitForFunction(() => document.getElementById('secret').value !== '', null, { timeout: 5000 });
    return desk.inputValue('#secret');
  };
  const password = p.locator('[data-copy="password"]');
  assertTrue(await password.isHidden(), 'nothing to copy yet');
  await p.fill('#password', 'typed by hand');
  await password.click();
  await p.waitForFunction(() => document.querySelector('[data-copy="password"]').textContent.includes('Copié'));
  assertEq('password typed by hand', `${await p.getAttribute('#password', 'type')} ${await copied()}`, 'a password of their own, which stays hidden');
  await p.click('#password-new');
  // The answer to the press before has to go first, or it is taken for this one's.
  await p.waitForFunction(() => document.querySelector('[data-copy="password"]').textContent === 'Copier', null, { timeout: 5000 });
  await password.click();
  await p.waitForFunction(() => document.querySelector('[data-copy="password"]').textContent.includes('Copié'));
  assertEq(await p.inputValue('#password'), await copied(), 'the one made up');
  await p.fill('#password', '');
  assertTrue(await password.isHidden(), 'nothing to copy any more');
  const { share, remove } = await createSecret(p, { text: 'à copier', password: 'for the reader' });
  const button = p.locator('[data-copy="share-link"]');
  await button.click();
  await button.click();
  await p.waitForFunction(() => document.querySelector('[data-copy="share-link"]').textContent.includes('Copié'));
  assertEq(share, await copied(), 'the sharing link');
  await p.click('[data-copy="delete-link"]');
  await p.waitForFunction(() => document.querySelector('[data-copy="delete-link"]').textContent.includes('Copié'));
  assertEq(remove, await copied(), 'the deletion link');
  await p.click('[data-copy="password-used"]');
  await p.waitForFunction(() => document.querySelector('[data-copy="password-used"]').textContent.includes('Copié'));
  assertEq('password for the reader', `${await p.getAttribute('#password-used', 'type')} ${await copied()}`, 'the password, without showing it');
  await p.waitForFunction(() => document.querySelector('[data-copy="share-link"]').textContent === 'Copier', null, { timeout: 5000 });
  await p.goto(share);
  await p.fill('#paste-password', 'for the reader');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  await p.click('[data-copy="secret-text"]');
  await p.waitForFunction(() => document.querySelector('[data-copy="secret-text"]').textContent.includes('Copié'));
  assertEq('à copier', await copied(), 'the text itself');
  await own.close();
});

await test('a link is handed to an application where the system offers it, and only there', async () => {
  const link = page.locator('[data-share="share-link"]');
  await createSecret(page, { text: 'sans menu de partage' });
  assertTrue(!(await link.isVisible()), 'no button that would do nothing');

  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const p = await own.newPage();
  await p.addInitScript(() => {
    navigator.share = (data) => {
      globalThis.shared = data;
      return globalThis.refusal ? Promise.reject(new DOMException('', globalThis.refusal)) : Promise.resolve();
    };
  });
  await login(p);
  const { share } = await createSecret(p, { text: 'à partager' });
  const button = p.locator('[data-share="share-link"]');
  await button.click();
  assertEq(JSON.stringify({ url: share }), JSON.stringify(await p.evaluate(() => globalThis.shared)), 'the whole link, key included, and nothing else');
  assertEq(0, await p.locator('[data-share="delete-link"]').count(), 'the deletion link is not for sharing');

  await p.evaluate(() => { globalThis.refusal = 'AbortError'; });
  await button.click();
  assertEq('Partager…', await button.textContent(), 'closing the menu is not a failure');
  await p.evaluate(() => { globalThis.refusal = 'NotAllowedError'; });
  await button.click();
  await p.waitForFunction(() => document.querySelector('[data-share="share-link"]').textContent.includes('Échec'));
  assertEq(share, await p.evaluate(() => getSelection().toString()), 'the link is left selected');

  await p.goto(`${BASE}/invitations.php`);
  await p.fill('#create-user input[name="username"]', 'browser-shared');
  await p.click('#create-user button');
  await p.click('[data-share="invitation-link"]');
  assertEq(await p.inputValue('#invitation-link'), (await p.evaluate(() => globalThis.shared)).url, 'an invitation too');
  await own.close();
});

await test('a copy the browser refuses is reported, with the text selected', async () => {
  const p = await context.newPage();
  await p.addInitScript(() => { navigator.clipboard.writeText = () => Promise.reject(new Error('refused')); });
  const { share } = await createSecret(p, { text: 'x', password: 'hidden' });
  const selected = async (id) => {
    await p.click(`[data-copy="${id}"]`);
    await p.waitForFunction((of) => document.querySelector(`[data-copy="${of}"]`).textContent.includes('Échec'), id);
    return p.evaluate((of) => {
      const field = document.getElementById(of);
      return `${field.type} ${field.value.slice(field.selectionStart, field.selectionEnd)}`;
    }, id);
  };
  assertEq(`text ${share}`, await selected('share-link'), 'ready to be copied by hand');
  assertEq('text hidden', await selected('password-used'), 'shown first: no browser copies from a field that hides what it holds');
  await p.close();
});

await test('the keyboard follows what appears, instead of starting over from the top', async () => {
  const focused = (p) => p.evaluate(() => document.activeElement.id);
  const { share } = await createSecret(page, { text: 'suivi', burn: true });
  assertEq('created', await focused(page), 'on the confirmation');
  await page.keyboard.press('Tab');
  assertEq('share-link', await focused(page), 'then the link to share');
  await page.click('#new-paste');
  assertEq('secret', await focused(page), 'back to the form');
  const p = await context.newPage();
  await p.goto(share);
  await p.click('#reveal-btn');
  await p.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  assertEq('content', await focused(p), 'and on the secret once revealed');
  await p.close();
});

// ---------------------------------------------------------------------------
group('Deletion link, seen from the browser');

await test('the creator can delete their secret through the link provided', async () => {
  const text = 'to be deleted';
  const { share, remove } = await createSecret(page, { text });
  assertEq(text, await readSecret(context, share), 'readable before deletion');

  const p = await context.newPage();
  const sent = [];
  p.on('request', (req) => sent.push(req.url()));
  await p.goto(remove);
  assertEq(text, await readSecret(context, share), 'opening the link has deleted nothing');
  await p.click('#delete-btn');
  await p.waitForSelector('#delete-outcome');
  assertTrue((await p.textContent('#delete-outcome')).includes('Secret supprimé'), 'deletion confirmed');
  const token = remove.split('#')[1];
  assertTrue(token.length === 24 && !sent.some((url) => url.includes(token)), 'the token is in no address requested');
  await p.close();

  const q = await context.newPage();
  await q.goto(share);
  await statusSays(q, 'n’existe pas ou plus');
  await q.close();
});

await test('a deletion link without its token says so and offers no button', async () => {
  const { remove } = await createSecret(page, { text: 'jeton perdu' });
  const p = await context.newPage();
  await p.goto(remove.split('#')[0]);
  await p.waitForSelector('#delete-error:not(.hidden)', { timeout: 5000 });
  assertTrue((await p.textContent('#delete-error')).includes('jeton de suppression'), 'the reason is named');
  assertTrue(await p.isDisabled('#delete-btn'), 'nothing to press');
  await p.close();
});

// ---------------------------------------------------------------------------
group('Expiry chosen by the creator');

await test('the date and time fields appear only once "specific date" is picked', async () => {
  await page.goto(`${BASE}/index.php`);
  assertTrue(!(await page.isVisible('#expire-date')), 'hidden under the ordinary lifetimes');
  await page.selectOption('#expire', 'custom');
  assertTrue(await page.isVisible('#expire-date'), 'a calendar for the date');
  assertTrue(await page.isVisible('#expire-time'), 'and a clock for the time');
  await page.selectOption('#expire', '1h');
  assertTrue(!(await page.isVisible('#expire-date')), 'and folded away again');
});

await test('they open on today, at the time it is', async () => {
  // An empty pair of fields would have to be filled twice over; what the
  // visitor usually changes is the day, not the minute.
  await page.goto(`${BASE}/index.php`);
  await page.selectOption('#expire', 'custom');
  const [date, time] = await Promise.all([page.inputValue('#expire-date'), page.inputValue('#expire-time')]);
  const soon = new Date(Date.now() + 120000);
  assertEq(dateValue(soon), date, "today's date");
  // Rounded up to the next whole minute, so the offer is never already past.
  const drift = Math.abs(new Date(`${date}T${time}`).getTime() - soon.getTime());
  assertTrue(drift < 61000, `within two minutes of now (got ${time})`);
  assertTrue(new Date(`${date}T${time}`).getTime() > Date.now(), 'and in the future');
});

await test('a secret that never expires is warned about before it is created', async () => {
  await page.goto(`${BASE}/index.php`);
  const warned = () => page.isVisible('#forever-warning');
  assertTrue(!(await warned()), 'nothing to warn about under the default lifetime');
  await page.selectOption('#expire', 'never');
  assertTrue(await warned(), 'warned as soon as it is picked');
  assertTrue((await page.textContent('#forever-warning')).includes('n’expirera jamais'), 'in plain words');
  await page.selectOption('#expire', 'custom');
  assertTrue(!(await warned()), 'gone with a date');
  await page.selectOption('#expire', '1d');
  assertTrue(!(await warned()), 'or with a lifetime');
});

await test('a secret expires at the instant its creator picked', async () => {
  // The field speaks the visitor's timezone; what the list shows is UTC. Both
  // must denote the same instant, which is what this checks.
  // The browser is nine hours ahead: reading its fields as UTC would show.
  const tokyo = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', timezoneId: 'Asia/Tokyo' });
  const author = await tokyo.newPage();
  await login(author);
  const when = new Date(Date.now() + 24 * 3600 * 1000);
  when.setUTCSeconds(0, 0);
  const there = new Date(when.getTime() + 9 * 3600 * 1000).toISOString();
  await author.fill('#secret', 'à durée choisie');
  await author.selectOption('#expire', 'custom');
  await author.fill('#expire-date', there.slice(0, 10));
  await author.fill('#expire-time', there.slice(11, 16));
  await author.click('#submit-btn');
  await author.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  const share = await author.inputValue('#share-link');
  await tokyo.close();
  assertEq('à durée choisie', await readSecret(context, share), 'readable in the meantime');

  await page.goto(`${BASE}/secrets.php`);
  const id = new URL(share).searchParams.get('id');
  // The instant travels in the element's datetime attribute; its text is
  // whatever the reader's timezone makes of it.
  const shown = await page.locator('article.secret').filter({ hasText: id }).first()
    .locator('.facts time').nth(1).getAttribute('datetime');
  assertEq(when.getTime(), new Date(shown).getTime(), 'the list holds the instant that was picked');
});

await test('a date already past never reaches the encryption', async () => {
  // Two lines of defence, and both are exercised here: the input carries a
  // "min", so the browser itself refuses to submit; and the script checks the
  // instant before encrypting, for the browsers that render datetime-local as a
  // plain text field and validate nothing.
  await page.goto(`${BASE}/index.php`);
  await page.fill('#secret', 'jamais chiffré');
  await page.selectOption('#expire', 'custom');
  const past = new Date(Date.now() - 86400000);
  await page.fill('#expire-date', dateValue(past));
  await page.fill('#expire-time', timeValue(past));

  await page.click('#submit-btn');
  await page.waitForTimeout(500);
  assertTrue(!(await page.isVisible('#result')), 'the browser refuses the form outright');

  // Same submission, with native validation out of the way.
  await page.evaluate(() => { document.getElementById('create-form').noValidate = true; });
  await page.click('#submit-btn');
  await page.waitForSelector('#create-error:not(.hidden)', { timeout: 20000 });
  const error = await page.textContent('#create-error');
  assertTrue(error.includes('à venir'), `the visitor is told what to fix (got: ${error})`);
  assertTrue(!(await page.isVisible('#result')), 'and still nothing was created');
  // The fields are put back on a usable instant rather than left at fault.
  assertTrue(
    new Date(`${await page.inputValue('#expire-date')}T${await page.inputValue('#expire-time')}`).getTime() > Date.now(),
    'the fields are reset to something usable',
  );
});
