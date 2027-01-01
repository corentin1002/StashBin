// The same pages on a phone.
import {
  BASE,
  assertEq,
  assertTrue,
  browser,
  createSecret,
  group,
  login,
  page,
  test,
} from './setup.mjs';

group('Phone-sized screens');

// The server sends the same HTML to every client: everything that makes the
// interface usable on a phone lives in the stylesheet, and nothing else in the
// test set would notice it breaking. 360x640 is the narrowest screen still
// worth designing for.
const phone = await browser.newContext({
  ignoreHTTPSErrors: true,
  locale: 'fr-FR',
  viewport: { width: 360, height: 640 },
  isMobile: true,
  hasTouch: true,
});
// Chromium has no sharing menu on Linux, a phone does: its button takes room.
await phone.addInitScript(() => { navigator.share = () => Promise.resolve(); });

/** How far the page sticks out of the viewport, and what sticks out. */
function sideways(p) {
  return p.evaluate(() => {
    const doc = document.documentElement;
    return {
      extra: doc.scrollWidth - doc.clientWidth,
      culprits: [...document.querySelectorAll('body *')]
        .filter((el) => {
          const r = el.getBoundingClientRect();
          return r.width > 0 && (r.right > doc.clientWidth + 1 || r.left < -1);
        })
        .map((el) => el.tagName.toLowerCase() + (el.id ? `#${el.id}` : '')),
    };
  });
}

/** Visible fields rendered below 16px. */
function tinyFields(p) {
  return p.evaluate(() => [...document.querySelectorAll('input:not([type="checkbox"]), select, textarea')]
    .filter((el) => el.getBoundingClientRect().height > 0 && parseFloat(getComputedStyle(el).fontSize) < 16)
    .map((el) => `${el.id || el.name}=${getComputedStyle(el).fontSize}`));
}

/** Visible tap targets shorter than 44px. A link inside a sentence is as tall as
 *  its line, which WCAG 2.5.8 allows. */
function tinyTargets(p) {
  return p.evaluate(() => [...document.querySelectorAll('button, a, label.checkbox, summary')]
    .filter((el) => {
      if (el.matches('p a')) return false;
      const h = el.getBoundingClientRect().height;
      return h > 0 && h < 44;
    })
    .map((el) => `${el.tagName.toLowerCase()}${el.id ? `#${el.id}` : ''}=${Math.round(el.getBoundingClientRect().height)}px`));
}

// Three pages measured together: the sign-in form, the creation page showing
// its result, and a reader facing a single 340-character line — the worst case
// for a narrow screen.
const signin = await phone.newPage();
await signin.goto(`${BASE}/login.php`);

const author = await phone.newPage();
await login(author);
const phoneLinks = await createSecret(author, {
  text: `ssh-rsa AAAAB3NzaC1yc2E${'x'.repeat(300)} user@host`,
  expire: '1h',
});

const reader = await phone.newPage();
await reader.goto(phoneLinks.share);
await reader.waitForSelector('#content:not(.hidden)', { timeout: 20000 });

const guarded = await createSecret(author, { text: 'protégé', password: 'phone', expire: '1h' });
const asked = await phone.newPage();
await asked.goto(guarded.share);
await asked.waitForSelector('#password-prompt:not(.hidden)', { timeout: 20000 });

// The inventory, with its access log unfolded: that table is the widest thing
// the interface has to fit on a phone.
const inventory = await phone.newPage();
await inventory.goto(`${BASE}/secrets.php`);
// Entries fold each other back through their shared name.
await inventory.evaluate(() => document.querySelectorAll('details').forEach((d) => {
  d.removeAttribute('name');
  d.open = true;
}));

const removal = await phone.newPage();
await removal.goto(guarded.remove);

const status = await phone.newPage();
await status.goto(`${BASE}/admin.php`);
await status.evaluate(() => document.querySelectorAll('main details').forEach((d) => { d.open = true; }));
const accounts = await phone.newPage();
await accounts.goto(`${BASE}/users.php`);
const links = await phone.newPage();
await links.goto(`${BASE}/invitations.php`);

const about = await phone.newPage();
await about.goto(`${BASE}/about.php`);

const phonePages = [
  ['about.php', about],
  ['admin.php', status],
  ['users.php', accounts],
  ['invitations.php', links],
  ['delete.php', removal],
  ['login.php', signin],
  ['index.php', author],
  ['view.php', reader],
  ['view.php (password)', asked],
  ['secrets.php', inventory],
];

await test('the longest labels stay inside: a replayed access, a wordy provider', async () => {
  for (const outcome of ['Lien rejoué, secret déjà disparu', 'Link erneut aufgerufen, Geheimnis bereits weg']) {
    const lines = await inventory.evaluate((text) => {
      const row = document.querySelector('.log tbody tr');
      row.cells[1].textContent = text;
      return row.querySelector('time').getClientRects().length;
    }, outcome);
    assertEq(1, lines, 'the date holds on one line');
  }
  await signin.evaluate(() => document.querySelector('form').insertAdjacentHTML('beforebegin',
    '<a class="btn wide" id="sso">Se connecter avec Contoso Corporate Identity Platform (Europe)</a>'));
  assertEq(0, (await sideways(signin)).extra, 'the sign-in button');
  await signin.evaluate(() => document.getElementById('sso').remove());
});

await test('every page fits a 360px screen without touching its edges', async () => {
  for (const [name, p] of phonePages) {
    const { extra, culprits } = await sideways(p);
    assertEq(0, extra, `${name}: ${extra}px too wide (${culprits.join(', ') || 'no element identified'})`);
    // Below its max-width the card fills the screen and its "auto" margin
    // collapses to zero, leaving border and rounded corners flush against the
    // edges.
    const left = await p.evaluate(() => Math.round(document.querySelector('main').getBoundingClientRect().left));
    assertTrue(left >= 8, `${name}: the card starts at ${left}px, flush against the edge`);
  }
});

await test('held sideways, the bar still shows the language and the name in full', async () => {
  for (const width of [641, 700, 780]) {
    // Opened that wide: Playwright hangs on resizing a phone in Firefox.
    const held = await browser.newContext({
      ignoreHTTPSErrors: true, locale: 'fr-FR', viewport: { width, height: 375 }, isMobile: true, hasTouch: true, storageState: await phone.storageState(),
    });
    const p = await held.newPage();
    await p.goto(`${BASE}/admin.php`);
    const cut = await p.evaluate(() => [...document.querySelectorAll('.menu summary span')]
      .filter((s) => s.scrollWidth > s.clientWidth && getComputedStyle(s).display !== 'inline').map((s) => s.textContent.trim()));
    assertEq('', cut.join(', '), `cut short at ${width}px`);
    await held.close();
  }
});

await test('the menus stay beside the name, and open within the screen', async () => {
  const p = await phone.newPage();
  await p.goto(`${BASE}/index.php`);
  const width = await p.evaluate(() => document.documentElement.clientWidth);
  const brand = await p.locator('.brand').boundingBox();
  for (const id of ['themes', 'languages', 'account-menu']) {
    const summary = await p.locator(`#${id} summary`).boundingBox();
    assertTrue(summary.y < brand.y + brand.height, `${id}: on the same line`);
    await p.click(`#${id} summary`);
    const panel = await p.locator(`#${id} > div`).boundingBox();
    assertTrue(panel.x >= 0 && panel.x + panel.width <= width, `${id}: from ${panel.x} to ${panel.x + panel.width}, on ${width}px`);
    await p.click(`#${id} summary`);
  }
  await p.close();
});

await test('no language on offer is too long for that screen', async () => {
  const offered = await signin.evaluate(() => [...document.querySelectorAll('#languages a')].map((a) => a.lang));
  assertTrue(offered.length > 1, 'several languages');
  const p = await phone.newPage();
  for (const lang of offered) {
    for (const name of ['about', 'index', 'secrets', 'account', 'tokens', 'admin', 'users', 'invitations']) {
      await p.goto(`${BASE}/${name}.php?lang=${lang}`);
      const { extra, culprits } = await sideways(p);
      assertEq(0, extra, `${name} in ${lang}: ${extra}px too wide (${culprits.join(', ')})`);
    }
  }
  // The choice is remembered, and the tests that follow read French.
  await p.goto(`${BASE}/index.php?lang=fr`);
  await p.close();
});

await test('the sign-in form stays centred on every width in between', async () => {
  const p = await browser.newPage();
  await p.goto(`${BASE}/login.php`);
  for (const width of [360, 620, 800, 1400]) {
    await p.setViewportSize({ width, height: 700 });
    const [left, right] = await p.evaluate(() => {
      const r = document.querySelector('main').getBoundingClientRect();
      return [r.left, document.documentElement.clientWidth - r.right];
    });
    assertTrue(Math.abs(left - right) <= 1, `${width}px: ${left}px on the left, ${right}px on the right`);
  }
  await p.close();
});

await test('no field is rendered below 16px, which would make Safari iOS zoom in on focus', async () => {
  // Under that size, iOS zooms the page in when a field takes focus and never
  // zooms back out: the rest of the form ends up off-screen.
  for (const [name, p] of phonePages) {
    assertEq('', (await tinyFields(p)).join(', '), `${name}: fields too small`);
  }
});

await test('buttons, links and checkbox rows can be hit with a fingertip', async () => {
  for (const [name, p] of phonePages) {
    assertEq('', (await tinyTargets(p)).join(', '), `${name}: targets under 44px`);
  }
});

await test('who opened a secret can be read without scrolling sideways', async () => {
  const cells = await inventory.evaluate(() => [...document.querySelectorAll('.log td')].map((td) => {
    const r = td.getBoundingClientRect();
    return r.left >= 0 && r.right <= document.documentElement.clientWidth && r.height > 0 && td.scrollWidth <= td.clientWidth + 1;
  }));
  assertTrue(cells.length >= 4, 'an access is listed');
  assertTrue(cells.every(Boolean), 'date, outcome, address and browser all on screen');
});

await test('the health page reads down the screen: level beside its check, settings in full', async () => {
  const seen = await status.evaluate(() => {
    const box = (el) => el.getBoundingClientRect();
    const settings = document.querySelector('.scroller:has(#settings)');
    return {
      apart: [...document.querySelectorAll('.check')]
        .filter((c) => box(c.querySelector('.badge')).top >= box(c.querySelector('strong')).bottom
          || box(c.querySelector('.badge')).bottom <= box(c.querySelector('strong')).top)
        .map((c) => c.dataset.check),
      looks: ['ok', 'warn'].map((level) => getComputedStyle(document.querySelector(`.check[data-level="${level}"] .badge`)).backgroundColor),
      hidden: settings.scrollWidth - settings.clientWidth,
    };
  });
  assertEq('', seen.apart.join(', '), 'levels away from the name they judge');
  assertTrue(seen.looks[0] !== seen.looks[1] && seen.looks[0] !== 'rgba(0, 0, 0, 0)', `what works has its own colour (${seen.looks})`);
  assertEq(0, seen.hidden, 'pixels of the settings out of sight');
});

await test('the complete journey goes through with taps alone', async () => {
  const p = await phone.newPage();
  await p.goto(`${BASE}/index.php`);
  const secret = 'écrit au doigt sur un téléphone';
  await p.fill('#secret', secret);
  // The system draws the list of choices, which nothing here can tap.
  await p.tap('#reads');
  await p.selectOption('#reads', '1');
  await p.fill('#password', 'phone');
  await p.tap('#submit-btn');
  await p.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  const share = await p.inputValue('#share-link');
  await p.close();

  const q = await phone.newPage();
  await q.goto(share);
  await q.waitForSelector('#burn-confirm:not(.hidden)', { timeout: 20000 });
  await q.waitForSelector('#password-prompt:not(.hidden)', { timeout: 20000 });
  await q.fill('#paste-password', 'phone');
  await q.tap('#password-form button[type="submit"]');
  await q.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  assertEq(secret, await q.textContent('#secret-text'), 'text read back unchanged');
  await q.close();
});

await test('a phone held sideways still shows more than the text area', async () => {
  // rows="10" is measured for a desktop screen: left alone, the text area
  // alone is taller than a landscape phone and the submit button never comes
  // into view.
  const landscape = await browser.newContext({
    ignoreHTTPSErrors: true,
    locale: 'fr-FR',
    viewport: { width: 667, height: 375 },
    isMobile: true,
    hasTouch: true,
  });
  const p = await landscape.newPage();
  await login(p);
  const height = await p.evaluate(() => Math.round(document.getElementById('secret').getBoundingClientRect().height));
  assertTrue(height <= 188, `the text area takes ${height}px of the 375 available`);
  await landscape.close();
});


await test('a chosen date comes right after the list it belongs to, for the eye and for the keyboard', async () => {
  await author.goto(`${BASE}/index.php`);
  await author.selectOption('#expire', 'custom');
  const tops = await author.evaluate(() => ['expire', 'expire-date', 'expire-time', 'reads'].map((id) => document.getElementById(id).getBoundingClientRect().top));
  assertEq(tops.toSorted((a, b) => a - b).join(), tops.join(), 'from top to bottom');
  await author.selectOption('#expire', '1h');
});

await test('the button that copies a long text stays within reach, and is not printed', async () => {
  const { share } = await createSecret(author, { text: 'line\n'.repeat(300) });
  await reader.goto(share);
  await reader.waitForSelector('#content:not(.hidden)');
  const copy = reader.locator('#text-content .copy');
  const box = await copy.boundingBox();
  assertTrue(box.y + box.height <= 640, `seen without scrolling: ${box.y}`);
  await reader.emulateMedia({ media: 'print', colorScheme: 'dark' });
  assertTrue(!(await copy.isVisible()), 'on paper there is nothing to press');
  const shade = await reader.evaluate(() => getComputedStyle(document.getElementById('secret-text')).color.match(/\d+/g).slice(0, 3).map(Number));
  assertTrue(Math.max(...shade) < 110, `dark on white: ${shade}`);
  await reader.emulateMedia({ media: null, colorScheme: null });
});

await phone.close();
