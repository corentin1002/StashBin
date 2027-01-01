// The form where the administrator imposes rules: a second instance, started by
// tests/run.sh on the same database, with a day at most and seven reads at most.
import { USER, PASS, assertEq, assertTrue, browser, dateValue, group, readSecret, test, timeValue } from './setup.mjs';

const RULED = process.env.STASHBIN_RULED_URL || 'http://127.0.0.1:8098';

group('Rules imposed by the administrator');

const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
const p = await own.newPage();
await p.goto(`${RULED}/login.php`);
await p.fill('input[name="username"]', USER);
await p.fill('input[name="password"]', PASS);
await Promise.all([p.waitForURL('**/index.php'), p.click('button[type="submit"]')]);

const values = (id) => p.$$eval(`#${id} option`, (options) => options.map((option) => option.value).join(' '));
const asked = [];
p.on('request', (req) => { if (req.method() === 'POST') asked.push(req.url()); });

await test('the form only offers what the rules allow', async () => {
  assertEq('1h 1d custom', await values('expire'), 'lifetimes');
  assertEq('1d', await p.inputValue('#expire'), 'the longest one first');
  assertEq('1 2 3 5 7 custom', await values('reads'), 'numbers of reads');
  assertEq('7', await p.inputValue('#reads'), 'the highest one first');
  assertTrue(await p.isVisible('#reads-help'), 'and what it means is explained');
});

await test('a number of reads typed over the limit is refused', async () => {
  await p.selectOption('#reads', 'custom');
  assertTrue(await p.getByLabel('de 1 à 7').isVisible(), 'the limit is written');
  for (const [count, valid] of [['8', false], ['7', true]]) {
    await p.fill('#reads-custom', count);
    assertEq(valid, await p.evaluate(() => document.getElementById('reads-custom').validity.valid), count);
  }
});

await test('a date past the limit is refused before anything is sent', async () => {
  await p.fill('#secret', 'held back');
  await p.selectOption('#expire', 'custom');
  const tomorrow = new Date(Date.now() + 86400000);
  assertEq(dateValue(tomorrow), await p.getAttribute('#expire-date', 'max'), 'the calendar stops there');
  const late = new Date(Date.now() + 86400000 + 300000);
  await p.evaluate(() => { document.getElementById('create-form').noValidate = true; });
  await p.fill('#expire-date', dateValue(late));
  await p.fill('#expire-time', timeValue(late));
  await p.click('#submit-btn');
  await p.waitForSelector('#create-error:not(.hidden)');
  assertTrue((await p.textContent('#create-error')).includes('au plus tard le'), await p.textContent('#create-error'));
  assertEq(0, asked.length, 'nothing sent');
  assertEq('held back', await p.inputValue('#secret'), 'and the text is still there');
});

await test('within the rules, the secret is created and opens with its password', async () => {
  await p.selectOption('#expire', '1h');
  await p.selectOption('#reads', '2');
  await p.fill('#password', 'typed by hand');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  const given = p.locator('#result').getByRole('textbox', { name: 'Mot de passe', exact: true });
  assertEq('password typed by hand', `${await given.getAttribute('type')} ${await given.inputValue()}`, 'given next to the link, hidden');
  await p.locator('#result').getByRole('button', { name: 'Afficher' }).click();
  assertEq('text', await given.getAttribute('type'), 'shown on demand');
  assertTrue(await given.evaluate((el) => document.getElementById(el.getAttribute('aria-describedby'))?.textContent.includes('un autre moyen que le lien') ?? false), 'said to go another way, aloud too');
  assertEq('held back', await readSecret(own, await p.inputValue('#share-link'), { password: 'typed by hand', confirmBurn: true }), 'read');
});

await test('the next secret starts from the rules again', async () => {
  await p.click('#new-paste');
  assertEq('7', await p.inputValue('#reads'), 'the number of reads');
  await p.fill('#secret', 'no password');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertTrue(await p.isHidden('#password-result'), 'without a password, none is given');
  await p.click('#new-paste');
  assertEq('', await p.inputValue('#password'), 'no password left');
  assertTrue(await p.isVisible('#reads-help'), 'explained');
});

await test('the password the page makes up is as long and as varied as asked, and is given with the link', async () => {
  const made = async () => p.inputValue('#password');
  await p.getByRole('button', { name: 'Générer un mot de passe' }).click();
  const usual = await made();
  assertTrue(/^(?=.*[a-z])(?=.*[A-Z])(?=.*[2-9])[a-zA-Z2-9]{20}$/.test(usual), usual);
  assertEq('text', await p.getAttribute('#password', 'type'), 'shown');
  const length = p.getByRole('slider', { name: 'Longueur' });
  await length.fill('31');
  await length.press('ArrowRight');
  assertEq('32 32', `${(await made()).length} ${await p.locator('#password-options output').textContent()}`, 'made again as the slider moves, which says how far');
  await p.getByLabel('Majuscules').uncheck();
  await p.getByLabel('Chiffres').uncheck();
  assertTrue(/^[a-z]{32}$/.test(await made()), await made());
  await p.getByLabel('Symboles').check();
  assertTrue(/^(?=.*[a-z])(?=.*[^a-z])[a-z*+=?@_:-]{32}$/.test(await made()), await made());
  await length.fill('20');
  const last = await made();
  await p.fill('#secret', 'made up');
  await p.click('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq(`password ${last}`, `${await p.getAttribute('#password-used', 'type')} ${await p.inputValue('#password-used')}`, 'given, hidden again although the one before was shown');
  await p.click('[data-reveal="password-used"]');
  await p.setViewportSize({ width: 360, height: 640 });
  assertTrue(await p.evaluate(() => { const el = document.getElementById('password-used'); return el.scrollWidth <= el.clientWidth; }), 'whole on a phone, to be read aloud');
  assertEq('made up', await readSecret(own, await p.inputValue('#share-link'), { password: last, confirmBurn: true }), 'read');
  await p.click('#new-paste');
  assertEq(' password', `${await made()} ${await p.getAttribute('#password', 'type')}`, 'gone with the next one');
});

await test('the choices come with a password made up here, and leave alone one that somebody typed', async () => {
  const options = p.getByRole('group', { name: 'Longueur et caractères' });
  assertTrue(await options.isHidden(), 'not before it is asked for');
  await p.getByRole('button', { name: 'Générer un mot de passe' }).click();
  assertTrue(await options.isVisible(), 'with it');
  await p.fill('#password', 'my own');
  assertTrue(await options.isHidden(), 'gone once it is somebody\'s own');
});

await test('nothing favours a character, and each kind asked for is there even in a short password', async () => {
  const { short, counts } = await p.evaluate(async () => {
    const { newPassword } = await import('/assets/js/password.js');
    const all = Array.from({ length: 20000 }, () => newPassword(20, [])).join('');
    return {
      short: Array.from({ length: 500 }, () => newPassword(12, ['capitals', 'digits', 'symbols'])),
      counts: Object.values(Object.groupBy(all, (c) => c)).map((c) => c.length),
    };
  });
  assertEq(0, short.filter((one) => ![/[a-z]/, /[A-Z]/, /[2-9]/, /[^a-zA-Z0-9]/].every((kind) => kind.test(one))).length, 'all four kinds');
  assertEq(23, counts.length, 'every letter');
  // 400,000 draws, 17,391 of each expected, give or take 129. Taking a byte modulo
  // 23 without care gives some of them 18,750.
  assertTrue(Math.min(...counts) > 17391 - 7 * 129 && Math.max(...counts) < 17391 + 7 * 129, `${Math.min(...counts)} to ${Math.max(...counts)}`);
});

await own.close();
