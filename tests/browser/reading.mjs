// What a reader sees when the connection is slow, or fails.
import { assertEq, assertTrue, context, createSecret, group, page, statusSays, test } from './setup.mjs';
import { relay } from './relay.mjs';

group('A secret on its way');

const fetching = (req) => req.url.includes('api.php?') && req.url.includes('v=3');

await test('the page says how much of a large secret has arrived', async () => {
  const text = 'x'.repeat(2_000_000);
  const { share } = await createSecret(page, { text });
  let release;
  const held = new Promise((done) => { release = done; });
  const slow = await relay(async (req, { status, headers, body }, res) => {
    if (!fetching(req)) return false;
    const part = Math.ceil(body.length * 0.6);
    res.writeHead(status, headers).write(body.subarray(0, part));
    await held;
    res.end(body.subarray(part));
    return true;
  });
  const p = await context.newPage();
  await p.goto(slow.through(share));
  await statusSays(p, 'Réception… 60\u00A0%');
  assertTrue(await p.isHidden('#content'), 'nothing shown before the end');
  release();
  await p.waitForSelector('#content:not(.hidden)');
  assertEq(text.length, (await p.textContent('#secret-text')).length, 'and all of it does');
  await p.close();
  slow.close();
});

await test('leaving while a single-use secret is on its way asks first', async () => {
  const { share } = await createSecret(page, { text: 'en chemin', burn: true });
  const p = await context.newPage();
  await p.goto(share);
  await p.route('**/api.php?*v=3', async (route) => {
    const res = await route.fetch();
    await new Promise((done) => setTimeout(done, 1500));
    await route.fulfill({ response: res });
  });
  let asked = 0;
  p.on('dialog', (d) => { asked += 1; d.dismiss(); });
  await p.click('#reveal-btn');
  await p.evaluate(() => setTimeout(() => location.reload(), 0));
  await p.waitForSelector('#content:not(.hidden)');
  assertEq('1 en chemin', `${asked} ${await p.textContent('#secret-text')}`, 'and it arrives');
  await p.close({ runBeforeUnload: false });
});

// The server has done its part, and the browser gets half of it: with nothing at all,
// some ask again by themselves.
async function losing(times = Infinity) {
  let left = times;
  const cut = await relay(async (req, { status, headers, body }, res) => {
    if (!fetching(req) || left === 0) return false;
    left -= 1;
    res.writeHead(status, headers);
    res.write(body.subarray(0, body.length / 2), () => res.destroy());
    return true;
  });
  return { ...cut, repair: () => { left = 0; } };
}

await test('a connection cut while a single-use secret arrives does not lose it', async () => {
  const { share } = await createSecret(page, { text: 'rattrapé', burn: true });
  const cut = await losing(1);
  const p = await context.newPage();
  await p.goto(cut.through(share));
  await p.click('#reveal-btn');
  await p.waitForSelector('#content:not(.hidden)');
  assertEq('rattrapé', await p.textContent('#secret-text'), 'the page asked again by itself');
  await p.close();

  const late = await context.newPage();
  await late.goto(share);
  await statusSays(late, 'n’existe pas');
  await late.close();
  cut.close();
});

await test('when it stays cut, the reader is told that the secret is not lost, and it is not', async () => {
  const { share } = await createSecret(page, { text: 'toujours là', burn: true });
  const cut = await losing();
  const p = await context.newPage();
  await p.goto(cut.through(share));
  await p.click('#reveal-btn');
  await statusSays(p, 'n’est pas perdu');
  // Somebody else meanwhile, who has the link.
  const other = await context.newPage();
  await other.goto(share);
  await statusSays(other, 'n’existe pas');
  await other.close();
  cut.repair();
  await p.reload();
  await p.waitForSelector('#content:not(.hidden)');
  assertEq('toujours là', await p.textContent('#secret-text'), 'without having to confirm twice');
  assertTrue(await p.isVisible('#burned-notice'), 'and it says this is the only copy');
  p.on('dialog', (d) => d.accept());
  await p.waitForTimeout(500);
  await p.reload();
  await statusSays(p, 'n’existe pas');
  await p.close();
  cut.close();
});

await test('a reading that is cut is not counted twice, and the button works again', async () => {
  const { share } = await createSecret(page, { text: 'deux fois', reads: 2 });
  const cut = await losing();
  const p = await context.newPage();
  await p.goto(cut.through(share));
  await p.click('#reveal-btn');
  await statusSays(p, 'n’est pas perdu');
  cut.repair();
  await p.click('#reveal-btn');
  await p.waitForSelector('#content:not(.hidden)');
  assertTrue((await p.textContent('#left-notice')).includes('encore être lu une fois'), 'one reading was spent, not three');
  await p.close();
  cut.close();
});

await test('a password mistyped before loading the page again can be typed again', async () => {
  const { share } = await createSecret(page, { text: 'second essai', burn: true, password: 'le bon' });
  const p = await context.newPage();
  p.on('dialog', (d) => d.accept());
  await p.goto(share);
  await p.fill('#paste-password', 'le mauvais');
  await p.press('#paste-password', 'Enter');
  await p.waitForSelector('#decrypt-error:not(.hidden)');
  await p.reload();
  await p.fill('#paste-password', 'le bon');
  await p.press('#paste-password', 'Enter');
  await p.waitForSelector('#content:not(.hidden)');
  assertEq('second essai', await p.textContent('#secret-text'), 'opened');
  await p.close();
});
