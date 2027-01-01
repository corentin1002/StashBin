// What a reader sees when the connection is slow, or fails.
import { assertEq, assertTrue, context, createSecret, group, page, statusSays, test } from './setup.mjs';
import { relay } from './relay.mjs';

group('A secret on its way');

const fetching = (req) => /api\.php\?.*v=3/.test(req.url);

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
