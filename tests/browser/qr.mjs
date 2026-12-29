// The QR code of a sharing link, read back by a reader that is not ours.
import jsQR from 'jsqr';
import { PNG } from 'pngjs';
import {
  BASE,
  assertEq,
  assertTrue,
  browser,
  createSecret,
  group,
  login,
  readSecret,
  test,
} from './setup.mjs';

group('QR code of the sharing link');

const decode = (pixels, width, height) => (jsQR.default ?? jsQR)(new Uint8ClampedArray(pixels), width, height)?.data ?? null;

/** What a camera pointed at the screen would read. */
async function scan(p) {
  const { data, width, height } = PNG.sync.read(await p.locator('#qr-image').screenshot());
  return decode(data, width, height);
}

const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', viewport: { width: 1000, height: 1100 } });
const sent = [];
own.on('request', (req) => sent.push(`${req.url()}\n${req.postData() ?? ''}`));
const p = await own.newPage();
await login(p);

await test('the code stays folded until it is asked for', async () => {
  await createSecret(p, { text: 'folded' });
  assertTrue(await p.isVisible('#qr summary'), 'the code is on offer');
  assertTrue(!(await p.isVisible('#qr-image')), 'and not shown');
});

await test('scanned from the screen, the code opens the secret', async () => {
  const { share } = await createSecret(p, { text: 'lu par le voisin' });
  await p.click('#qr summary');
  const read = await scan(p);
  assertEq(share, read, 'the whole link, key included');
  assertEq('lu par le voisin', await readSecret(own, read), 'the secret it opens');
});

await test('showing the code sends nothing to the server', async () => {
  const { share } = await createSecret(p, { text: 'drawn here' });
  const before = sent.length;
  await p.click('#qr summary');
  await scan(p);
  assertEq('', sent.slice(before).join('\n'), 'requests while the code is shown');
  assertEq(0, sent.filter((r) => r.includes(share.split('#')[1])).length, 'requests carrying the key');
});

await test('the next secret gets its own code, folded again', async () => {
  const first = await createSecret(p, { text: 'premier' });
  await p.click('#qr summary');
  await p.click('#new-paste');
  await p.fill('#secret', 'second');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertTrue(!(await p.isVisible('#qr-image')), 'folded');
  await p.click('#qr summary');
  const share = await p.inputValue('#share-link');
  assertTrue(share !== first.share, 'another link');
  assertEq(share, await scan(p), 'the code follows it');
});

await test('the code can be read with the dark theme, on a phone too', async () => {
  const dark = await browser.newContext({
    ignoreHTTPSErrors: true, locale: 'fr-FR', colorScheme: 'dark', viewport: { width: 360, height: 800 }, isMobile: true, hasTouch: true,
  });
  const q = await dark.newPage();
  await login(q);
  const { share } = await createSecret(q, { text: 'dans le noir' });
  await q.tap('#qr summary');
  assertEq(share, await scan(q), 'link read back');
  // This reader makes do with black on dark grey; a phone's may not.
  const { data, width } = PNG.sync.read(await q.locator('#qr-image').screenshot());
  assertEq(255, data[(2 * width + Math.floor(width / 2)) * 4], 'the edge of the code is white');
  const box = await q.locator('#qr-image').boundingBox();
  assertTrue(box.x >= 0 && box.x + box.width <= 360, `inside the screen: from ${box.x} to ${box.x + box.width}`);
  assertTrue((await q.locator('#qr summary').boundingBox()).height >= 44, 'a fingertip opens it');
  await dark.close();
});

await test('a link of any length is read back, or gets no code at all', async () => {
  // The first and last lengths of each size of code.
  const last = [14, 26, 42, 62, 84, 106, 122, 152, 180, 213, 251, 287, 331, 362, 412, 450, 504, 560, 624, 666];
  const lengths = last.flatMap((n) => [n, n + 1]);
  const codes = await p.evaluate(async ({ base, wanted }) => {
    const { qrModules } = await import(`${base}/assets/js/qr.js`);
    return wanted.map((n) => {
      const text = Array.from({ length: n }, (_, i) => 'aZ09-_#?=/:.'[(i * i + n) % 12]).join('');
      return { n, text, rows: qrModules(text)?.map((row) => row.map(Number)) ?? null };
    });
  }, { base: BASE, wanted: lengths });
  for (const { n, text, rows } of codes) {
    if (n > 666) {
      assertEq(null, rows, `${n} bytes: no code`);
      continue;
    }
    const scale = 4;
    const side = (rows.length + 8) * scale;
    const pixels = Array.from({ length: side * side }, (_, i) => {
      const [x, y] = [i % side, Math.floor(i / side)].map((v) => Math.floor(v / scale) - 4);
      const shade = rows[y]?.[x] ? 0 : 255;
      return [shade, shade, shade, 255];
    }).flat();
    assertEq(text, decode(pixels, side, side), `${n} bytes`);
  }
});

await own.close();
