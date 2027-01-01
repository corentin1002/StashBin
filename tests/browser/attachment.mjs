// Attaching a file: what leaves the browser, and what a hostile one can do to
// whoever opens the link.
import { readFileSync } from 'node:fs';
import { connect, createServer } from 'node:net';
import { another, BASE, ENGINE, assertEq, assertTrue, browser, context, createSecret, group, lab, login, page, readSecret, statusSays, test } from './setup.mjs';

await lab.evaluate(async () => { globalThis.bundle = await import('/assets/js/content.js'); });

const ODD_BYTES = Buffer.from([0, 255, 13, 10, 0, 239, 187, 191, 128, 1]);

/** Sends a content that our own page would never have written, as an attacker with an account can. */
async function plant(content, { burn = false } = {}) {
  await page.goto(`${BASE}/index.php`);
  return page.evaluate(async ({ text, name, bytes, burn: once }) => {
    const { seal } = await import('/assets/js/content.js');
    const { urlKey, payload } = await seal({ text, files: name === undefined ? [] : [{ name, size: bytes.length, bytes: new Uint8Array(bytes) }] }, '');
    const res = await fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content },
      body: JSON.stringify({ payload, expire: '1h', burn: once }),
    });
    return `${new URL('view.php', location.href).href}?id=${(await res.json()).id}#${urlKey}`;
  }, { ...content, burn });
}

async function openLink(link, own = context) {
  const p = await own.newPage();
  await p.goto(link);
  await p.waitForSelector('#content:not(.hidden)', { timeout: 20000 });
  return p;
}

/** The name a file is saved under: WebKit, on Linux, writes spaces as underscores. */
const saved = (name) => (ENGINE === 'webkit' ? name.replaceAll(' ', '_') : name);

async function download(p, rank = 0) {
  const [file] = await Promise.all([p.waitForEvent('download'), p.locator('.file-save').nth(rank).click()]);
  return { name: file.suggestedFilename(), bytes: readFileSync(await file.path()) };
}

group('Attached file — what is encrypted');

await test('a text and files come back unchanged, by the format the README gives', async () => {
  // Decrypted here by Node rather than by the code that encrypted.
  const { payload, urlKey } = await lab.evaluate((bytes) => bundle.seal(
    { text: 'été 🔐', files: [{ name: 'clé.pem', size: 10, bytes: new Uint8Array(bytes) }, { name: 'b', size: 1, bytes: new Uint8Array([7]) }] }, 'phrase'
  ), [...ODD_BYTES]);
  const raw = (s) => Buffer.from(s, 'base64url');
  const base = await crypto.subtle.importKey('raw', Buffer.concat([raw(urlKey), Buffer.from('phrase')]), 'PBKDF2', false, ['deriveKey']);
  const key = await crypto.subtle.deriveKey(
    { name: 'PBKDF2', salt: raw(payload.salt), iterations: payload.iter, hash: 'SHA-256' }, base, { name: 'AES-GCM', length: 256 }, false, ['decrypt']
  );
  const plain = Buffer.from(await crypto.subtle.decrypt(
    { name: 'AES-GCM', iv: raw(payload.iv), additionalData: Buffer.from('stashbin:3') }, key, raw(payload.ct)
  ));
  const length = plain.readUInt32BE(0);
  assertEq('{"text":"été 🔐","files":[{"name":"clé.pem","size":10},{"name":"b","size":1}]}', plain.subarray(4, 4 + length).toString(), 'the header');
  assertTrue(Buffer.concat([ODD_BYTES, Buffer.from([7])]).equals(plain.subarray(4 + length)), 'then the bytes of the files');
  assertEq('ct,iter,iv,pwd,salt,v', Object.keys(payload).sort().join(), 'and the payload says nothing more');
});

await test('one format cannot be passed off as the other', async () => {
  const refused = await lab.evaluate(async () => {
    const fails = (promise) => promise.then(() => false, () => true);
    const two = await bundle.seal({ text: 'x', files: [] }, '');
    // The first format, as a program writes it.
    const raw = (n) => crypto.getRandomValues(new Uint8Array(n));
    const [k, salt, iv] = [raw(32), raw(16), raw(12)];
    const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await deriveKey(k, '', salt, 1), new TextEncoder().encode('x'));
    const one = { urlKey: b64encode(k), payload: { v: 1, iv: b64encode(iv), salt: b64encode(salt), iter: 1, pwd: 0, ct: b64encode(ct) } };
    return [await fails(decryptPayload(two.payload, two.urlKey, '')), await fails(bundle.open(one.payload, one.urlKey, '')),
      await fails(bundle.open({ ...two.payload, v: 2 }, two.urlKey, ''))];
  });
  assertEq('true,true,true', refused.join(), 'refused each time');
});

// Encrypts bytes of our choosing as one format or the other, then opens them.
await lab.evaluate(() => {
  globalThis.reopen = async (version, header, after = []) => {
    const h = typeof header === 'string' ? new TextEncoder().encode(header) : header;
    const bytes = after === null ? h : new Uint8Array([0, 0, h.length >> 8, h.length & 255, ...h, ...after]);
    const [k, salt, iv] = [32, 16, 12].map((n) => crypto.getRandomValues(new Uint8Array(n)));
    const key = await deriveKey(k, '', salt, 1);
    const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: new TextEncoder().encode(`stashbin:${version}`) }, key, bytes);
    return bundle.open({ v: version, iv: b64encode(iv), salt: b64encode(salt), iter: 1, pwd: 0, ct: b64encode(ct) }, b64encode(k), '')
      .then(({ text, files }) => JSON.stringify([text, files.map((f) => [f.name, [...f.bytes]])]), (err) => err.code);
  };
});

await test('a content that makes no sense is refused as a whole', async () => {
  const codes = await lab.evaluate(() => {
    const list = (files, after) => reopen(3, JSON.stringify({ text: 'x', files }), after);
    return Promise.all([
      ...[[], [0, 0, 0], [255, 255, 255, 255, 123, 125], [0, 0, 0, 9, 123, 125]].map((b) => reopen(3, new Uint8Array(b), null)),
      ...['not json', 'null', '[]', '{}', '{"text":1}', '{"text":"x"}', new Uint8Array([34, 255, 34])].map((h) => reopen(3, h)),
      list({}), list([], [1]), list([null]), list([{ size: 1 }], [1]), list([{ name: ['a'], size: 1 }], [1]), list([{ name: 'a' }], [1]),
      list([{ name: 'a', size: '1' }], [1]), list([{ name: 'a', size: -1 }, { name: 'b', size: 2 }], [1]), list([{ name: 'a', size: 0.5 }], [1]),
      list([{ name: 'a', size: 2 }], [1]), list([{ name: 'a', size: 1 }], [1, 2]), list(Array(51).fill({ name: 'a', size: 0 })),
      reopen(2, '{"text":"x"}', [1]), reopen(2, '{"text":"x","name":null}', [1]), reopen(2, '{"text":"x","name":["a"]}', [1]),
    ]);
  });
  assertEq('damaged', [...new Set(codes)].join(' | '), 'every one of them');
});

await test('links handed out before several files were possible still open', async () => {
  const got = await lab.evaluate(() => Promise.all([
    reopen(2, '{"text":"old","name":"a.txt"}', [1, 2]), reopen(2, '{"text":"old"}'), reopen(3, '{"text":"new","files":[{"name":"a","size":1},{"name":"b","size":2}]}', [1, 2, 3]),
  ]));
  assertEq('["old",[["a.txt",[1,2]]]] ["old",[]] ["new",[["a",[1]],["b",[2,3]]]]', got.join(' '), 'one file, none, or several');
});

group('Attached file — names');

await test('a name cannot lead elsewhere, hide its extension or read backwards', async () => {
  const names = {
    'report.pdf': 'report.pdf',
    '.env': '.env',
    'clé privée (1).pem': 'clé privée (1).pem',
    '../../etc/passwd': '.._.._etc_passwd',
    'C:\\Windows\\a.exe': 'C__Windows_a.exe',
    'invoice\u202Efdp.exe': 'invoicefdp.exe',
    'a\u200B\u0000\n\u2066b.txt': 'ab.txt',
    [`facture.pdf${' '.repeat(200)}.exe`]: 'facture.pdf .exe',
    [`facture.pdf${'\u3164\u2800'.repeat(50)}.exe`]: 'facture.pdf.exe',
    'setup.exe. . ': 'setup.exe',
    'setup.exe\u200B.': 'setup.exe',
    'a.exe\u{E0100}': 'a.exe',
    'CON.txt': '_CON.txt',
    'com1': '_com1',
    'contract.txt': 'contract.txt',
    'a<b>"c|d?e*.txt': 'a_b__c_d_e_.txt',
    '..': 'file',
    '': 'file',
    '\uD800.txt': '.txt',
  };
  const got = await lab.evaluate((list) => list.map((n) => bundle.safeName(n)), Object.keys(names));
  Object.values(names).forEach((expected, i) => assertEq(expected, got[i], JSON.stringify(Object.keys(names)[i])));

  const long = await lab.evaluate(() => bundle.safeName(`${'🔐'.repeat(500)}.pdf.exe`));
  assertEq(120, [...long].length, 'cut to a length that can be shown');
  assertTrue(long.endsWith('.pdf.exe'), 'and never at the end');

  const took = await lab.evaluate(() => {
    const start = performance.now();
    const name = bundle.safeName(`${'. '.repeat(500000)}x.exe`);
    return [performance.now() - start, name];
  });
  assertTrue(took[0] < 1000 && took[1].endsWith('x.exe'), `an endless name does not freeze the page (${took})`);
});

await test('what can run on opening is told from what cannot', async () => {
  const [risky, plain] = await lab.evaluate(() => [
    ['a.exe', 'a.PS1', 'a.pdf.scr', 'a.docm', 'a.lnk', 'a.html', 'a.svg', 'a.command', 'a.sh', 'a.iso'],
    ['a.pdf', 'a.pem', '.env', 'exe', 'a.exe.txt', 'a.docx', 'a.zip', 'a.png'],
  ].map((names) => names.filter((n) => bundle.isRisky(n)).join()));
  assertEq('a.exe,a.PS1,a.pdf.scr,a.docm,a.lnk,a.html,a.svg,a.command,a.sh,a.iso', risky, 'warned about');
  assertEq('', plain, 'left alone');
});

group('Attached file — journeys');

await test('a file goes from one browser to another, and the server learns nothing of it', async () => {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  const sent = [];
  own.on('request', (req) => sent.push(`${req.url()}\n${JSON.stringify(req.headers())}\n${req.postData() ?? ''}`));
  const p = await own.newPage();
  await login(p);
  const bytes = Buffer.concat([Buffer.from('content-to-look-for'), ODD_BYTES]);
  const { share } = await createSecret(p, {
    text: 'with a word', file: { name: 'name-to-look-for.p12', mimeType: 'application/x-pkcs12', buffer: bytes },
  });
  const reader = await openLink(share, own);
  assertEq('with a word', await reader.textContent('#secret-text'), 'the text');
  assertEq('name-to-look-for.p12', await reader.textContent('.file-name'), 'the name shown');
  assertTrue(await reader.isHidden('.file-risky'), 'nothing alarming about it');
  assertTrue(await reader.isVisible('text=chercher de virus'), 'but nobody checked it, and the page says so');
  const got = await download(reader);
  assertEq('name-to-look-for.p12', got.name, 'the name saved');
  assertTrue(bytes.equals(got.bytes), 'the bytes, unchanged');
  await own.close();
  assertTrue(sent.some((r) => r.includes('"ct"')), 'the ciphertext was seen leaving');
  for (const trace of ['name-to-look-for', 'content-to-look-for', Buffer.from('content-to-look-for').toString('base64'), 'pkcs12', 'multipart']) {
    assertEq(0, sent.filter((r) => r.includes(trace)).length, `requests carrying ${trace}`);
  }
});

await test('a file needs no text, takes a password, and can be read only once', async () => {
  const { share } = await createSecret(page, {
    text: '', file: { name: 'id_ed25519', mimeType: '', buffer: ODD_BYTES }, password: 'phrase', burn: true,
  });
  const p = await context.newPage();
  await p.goto(share);
  await p.waitForSelector('#password-prompt:not(.hidden)');
  await p.fill('#paste-password', 'wrong');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#decrypt-error:not(.hidden)');
  assertTrue(await p.isHidden('#file-content'), 'nothing of the file before the password');
  const asked = p.waitForEvent('dialog', { timeout: 5000 }).then((d) => d.dismiss().then(() => d.type()), () => 'nothing');
  await p.evaluate(() => setTimeout(() => location.reload(), 0));
  assertEq('beforeunload', await asked, 'leaving now would lose it: the browser asks');
  await p.fill('#paste-password', 'phrase');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#content:not(.hidden)');
  assertTrue(await p.isHidden('#text-content'), 'no empty frame for a text that is not there');
  assertTrue(ODD_BYTES.equals((await download(p)).bytes), 'downloaded');
  assertTrue(ODD_BYTES.equals((await download(p)).bytes), 'and again, the page being the only copy');
  await p.close({ runBeforeUnload: false });
  const late = await context.newPage();
  await late.goto(share);
  await statusSays(late, 'n’existe pas ou plus');
  await late.close();
});

await test('a page disguised as a file is saved, never opened', async () => {
  const html = Buffer.from('<script>parent.document.title = "owned"; fetch("/secrets.php")</script>');
  const link = await plant({ text: '<img src=x onerror=alert(1)>', name: '../<b>x</b>\u202Elmth.html', bytes: [...html] });
  const p = await openLink(link);
  const opened = [];
  const note = (other) => opened.push(other.url());
  context.on('page', note);
  assertEq('.._<b>x<_b>lmth.html'.replace(/[<>]/g, '_'), await p.textContent('.file-name'), 'a harmless name');
  assertEq(0, await p.locator('#content b, #content img').count(), 'no markup of theirs in the page');
  assertTrue(await p.isVisible('.file-risky'), 'the firm warning');
  const types = await p.evaluate(() => {
    const seen = [];
    const create = URL.createObjectURL;
    URL.createObjectURL = (blob) => { seen.push(blob.type); return create.call(URL, blob); };
    globalThis.seenTypes = seen;
    return seen;
  });
  assertEq(0, types.length, 'nothing is made ready before it is asked for');
  const address = p.url();
  const got = await download(p);
  assertTrue(html.equals(got.bytes), 'its bytes are handed over as they are');
  assertEq('application/octet-stream', (await p.evaluate(() => globalThis.seenTypes)).join(), 'as no type a browser would display');
  assertEq(address, p.url(), 'the page did not move');
  context.off('page', note);
  assertEq(0, opened.length, 'and no other opened');
  await p.close();
});

await test('a page older than the file format does not use up a single-use secret', async () => {
  const link = await plant({ text: 'still there', name: 'a.txt', bytes: [1] }, { burn: true });
  const id = new URL(link).searchParams.get('id');
  const answer = await page.evaluate(async (i) => { const r = await fetch(`api.php?id=${i}&v=2`); return [r.status, (await r.json()).code]; }, id);
  assertEq('409,outdated_page', answer.join(), 'told to reload');
  assertEq('still there', await readSecret(context, link, { confirmBurn: true }), 'and the secret waited');
});

await test('a script that knows nothing of files still shows the text it fetched', async () => {
  // What the previous view.js did once it had the text: a single-use secret is
  // already destroyed by then.
  const p = await context.newPage();
  await p.route('**/assets/js/view.js*', (route) => route.fulfill({ contentType: 'text/javascript', body: `
    document.getElementById('secret-text').textContent = 'the only copy';
    document.getElementById('content').classList.remove('hidden');` }));
  await p.goto(`${BASE}/view.php?id=AAAAAAAAAAAAAAAA#x`);
  await p.waitForSelector('#content:not(.hidden)');
  assertTrue(await p.isVisible('#secret-text'), 'the text');
  assertTrue(await p.isVisible('[data-copy="secret-text"]'), 'and its button');
  assertTrue(await p.isHidden('#file-content'), 'without a file that is not there');
  await p.close();
});

await test('pressing Enter twice on the password still saves the file once', async () => {
  const { share } = await createSecret(page, { text: '', file: { name: 'a.txt', mimeType: '', buffer: ODD_BYTES }, password: 'phrase' });
  const p = await context.newPage();
  await p.goto(share);
  await p.waitForSelector('#password-prompt:not(.hidden)');
  await p.fill('#paste-password', 'phrase');
  await p.evaluate(() => { for (let i = 0; i < 2; i += 1) document.querySelector('#password-form button[type="submit"]').click(); });
  await p.waitForSelector('#content:not(.hidden)');
  await p.waitForTimeout(1500);
  let saved = 0;
  p.on('download', () => { saved += 1; });
  await p.click('.file-save');
  await p.waitForTimeout(500);
  assertEq(1, saved, 'files saved');
  await p.close();
});

await test('a secret that opens on nonsense is said to be damaged, password or not', async () => {
  for (const password of ['', 'phrase']) {
    await page.goto(`${BASE}/index.php`);
    const link = await page.evaluate(async (pass) => {
      const { seal } = await import('/assets/js/content.js');
      const { urlKey, payload } = await seal({ text: 42, files: [] }, pass);
      const res = await fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify({ payload, expire: '1h' }),
      });
      return `${new URL('view.php', location.href).href}?id=${(await res.json()).id}#${urlKey}`;
    }, password);
    const p = await context.newPage();
    await p.goto(link);
    if (password) {
      await p.waitForSelector('#password-prompt:not(.hidden)');
      await p.fill('#paste-password', password);
      await p.click('#password-form button[type="submit"]');
    }
    await statusSays(p, 'abîmé');
    assertTrue(await p.isVisible('#status') && await p.isHidden('#content') && await p.isHidden('#password-prompt'), 'and nothing else is offered');
    await p.close();
  }
});

await test('several files are picked in several goes, and each is saved under its name', async () => {
  await page.goto(`${BASE}/index.php`);
  const file = (name, ...bytes) => ({ name, mimeType: '', buffer: Buffer.from(bytes) });
  assertTrue((await page.textContent('#file-limit')).includes('10,4 Mio au plus'), 'the limit is said beforehand');
  const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.click('#file-add')]);
  assertTrue(chooser.isMultiple(), 'several at once');
  await page.selectOption('#reads', '');
  await chooser.setFiles([file('a.txt', 1), file('b.exe', 2, 2)]);
  await page.setInputFiles('#file', [file('c.txt', 3), file('d.txt', 4)]);
  assertEq('a.txt,b.exe,c.txt,d.txt', (await page.locator('#files .file-name').allTextContents()).join(), 'added to the first ones');
  await page.evaluate(() => {
    const twice = new DataTransfer();
    for (let i = 0; i < 2; i++) twice.items.add(new File(['same'], 'twice.txt', { lastModified: 1 }));
    const field = document.getElementById('file');
    field.files = twice.files;
    field.dispatchEvent(new Event('change'));
  });
  assertEq(1, await page.locator('#files .file-name', { hasText: 'twice.txt' }).count(), 'the same one twice is one file');
  await page.getByRole('button', { name: 'Retirer twice.txt' }).click();
  await page.getByRole('button', { name: 'Retirer c.txt' }).click();
  assertTrue((await page.textContent('#file-limit')).includes('4 o de fichiers'), 'what they take together');
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  const p = await openLink(await page.inputValue('#share-link'));
  assertEq('3 fichiers joints', await p.textContent('#file-heading'), 'how many');
  for (const [rank, name, bytes] of [[0, 'a.txt', '1'], [1, 'b.exe', '2,2'], [2, 'd.txt', '4']]) {
    const got = await download(p, rank);
    assertEq(`${name}:${bytes}`, `${got.name}:${[...got.bytes].join()}`, name);
  }
  assertEq('false,true,false', (await p.locator('.file-risky').evaluateAll((all) => all.map((e) => e.checkVisibility()))).join(), 'only the program is warned about');
  await p.close();
});

await test('what a program encrypted and sent opens in the browser, files included', async () => {
  // tests/api/basic.php checks that clients/stash.php produces this very vector.
  const vector = JSON.parse(readFileSync('/app/tests/vector-files.json', 'utf8'));
  await page.goto(`${BASE}/index.php`);
  const link = await page.evaluate(async ({ payload, urlKey, linkProof }) => {
    const res = await fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content },
      body: JSON.stringify({ payload, link_proof: linkProof, expire: '1h' }),
    });
    return `${new URL('view.php', location.href).href}?id=${(await res.json()).id}#${urlKey}`;
  }, vector);
  const p = await context.newPage();
  await p.goto(link);
  await p.waitForSelector('#password-prompt:not(.hidden)');
  await p.fill('#paste-password', vector.password);
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#content:not(.hidden)');
  assertEq(vector.text, await p.textContent('#secret-text'), 'the text');
  for (const [rank, { name, base64 }] of vector.files.entries()) {
    const got = await download(p, rank);
    assertEq(`${saved(name)} ${base64}`, `${got.name} ${got.bytes.toString('base64')}`, name);
  }
  await p.close();
});

await test('too many files are refused as soon as they are picked', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.setInputFiles('#file', Array.from({ length: 51 }, (_, i) => ({ name: `${i}`, mimeType: '', buffer: Buffer.from('1') })));
  assertTrue((await page.textContent('#file-error')).includes('50 au plus'), 'says how many');
  await page.locator('.file-remove').first().click();
  assertTrue(await page.isHidden('#file-error'), 'one less is enough');
});

await test('a page says how the sending goes, and gives the form back if it fails', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.fill('#secret', 'typed');
  await page.setInputFiles('#file', { name: 'a.bin', mimeType: '', buffer: Buffer.alloc(200000, 1) });
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  await page.route('**/api.php', async (route) => { await held; await route.abort(); });
  await page.click('#submit-btn');
  await page.waitForSelector('#sending:not(.hidden)');
  assertTrue(await page.isHidden('#create-form') && await page.isVisible('#sending-bar'), 'in place of the form');
  release();
  await page.waitForSelector('#create-error:not(.hidden)');
  await page.unroute('**/api.php');
  assertTrue(await page.isVisible('#create-form') && await page.isHidden('#sending'), 'the form is back');
  assertEq('typed 1', `${await page.inputValue('#secret')} ${await page.locator('#files li').count()}`, 'with everything in it');

  await page.route('**/api.php', (route) => route.fulfill({ status: 413, contentType: 'text/html', body: '<h1>413</h1>' }));
  await page.click('#submit-btn');
  await page.waitForFunction(() => document.getElementById('create-error').textContent.includes('de cette taille'));
  await page.unroute('**/api.php');

  // The real thing, through a line slow enough to be seen moving.
  const line = createServer((from) => {
    const to = connect(Number(new URL(BASE).port || 80), new URL(BASE).hostname);
    from.on('data', (bytes) => {
      to.write(bytes);
      from.pause();
      setTimeout(() => from.resume(), bytes.length / 4000);
    });
    to.pipe(from);
    from.on('error', () => to.destroy()).on('end', () => to.end());
    to.on('error', () => from.destroy());
  });
  await new Promise((resolve) => { line.listen(0, '127.0.0.1', resolve); });
  await page.goto(`http://127.0.0.1:${line.address().port}/index.php`);
  await page.setInputFiles('#file', { name: 'a.bin', mimeType: '', buffer: Buffer.alloc(8000000, 1) });
  const steps = await page.evaluate(() => {
    const seen = [];
    globalThis.steps = seen;
    new MutationObserver(() => seen.push(document.getElementById('sending-step').textContent)).observe(document.getElementById('sending-step'), { childList: true });
    return seen.length;
  });
  assertEq(0, steps, 'nothing yet');
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertTrue(await page.isHidden('#sending'), 'gone once it is done');
  const said = await page.evaluate(() => globalThis.steps);
  assertTrue(said.some((s) => /^Envoi… \d+\u00a0%$/.test(s)), `a percentage (${said.join(' | ')})`);
  assertEq('Enregistrement…', said.at(-1), 'then the server puts it away');
  await page.goto(`${BASE}/index.php`);
  line.close();
});

await test('a file that changed since it was picked is not sent half-read', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.setInputFiles('#file', { name: 'a.txt', mimeType: '', buffer: Buffer.from('1') });
  for (const [how, words] of [['throw new DOMException("gone", "NotReadableError")', 'plus lisible'], ['return new ArrayBuffer(0)', 'vide']]) {
    await page.evaluate((body) => { File.prototype.arrayBuffer = new Function(`return (async () => { ${body} })()`); }, how);
    await page.click('#submit-btn');
    await page.waitForFunction((w) => document.getElementById('create-error').textContent.includes(w), words);
    assertTrue(await page.isVisible('#create-form'), 'the form is still there');
  }
});

await test('leaving with a file picked and nothing typed asks first', async () => {
  const p = await context.newPage();
  await p.goto(`${BASE}/index.php`);
  await p.setInputFiles('#file', { name: 'a.txt', mimeType: '', buffer: Buffer.from('1') });
  await p.click('h1');
  let asked = 0;
  p.on('dialog', (d) => { asked += 1; d.dismiss(); });
  await p.evaluate(() => setTimeout(() => location.reload(), 0));
  await p.waitForTimeout(500);
  assertEq(1, asked, 'the browser asks');
  await p.close({ runBeforeUnload: false });
});

await test('an empty file, or one too large, is refused before anything is sent', async () => {
  await page.goto(`${BASE}/index.php`);
  await page.selectOption('#reads', '');
  let sent = 0;
  const count = (req) => { if (req.method() === 'POST') sent += 1; };
  page.on('request', count);
  const max = Number(await page.getAttribute('#file', 'data-max'));
  const pick = async (size) => {
    while (await page.locator('.file-remove').count()) await page.locator('.file-remove').first().click();
    await page.setInputFiles('#file', { name: 'f.bin', mimeType: '', buffer: Buffer.alloc(size, 7) });
  };
  const says = async (words) => {
    assertTrue((await page.textContent('#file-error')).includes(words), `says: ${words}`);
    await page.click('#submit-btn');
    assertTrue(await page.isVisible('#create-form'), 'still on the form');
  };
  await pick(0);
  await says('vide');
  await pick(max);
  await says('10,4 Mio au plus');
  assertEq(0, sent, 'nothing left');

  // To the byte: what is accepted when picked is accepted when sent.
  const largest = await page.evaluate(async (m) => {
    const { contentLimit } = await import('/assets/js/content.js');
    return contentLimit(m) - JSON.stringify({ text: '', files: [{ name: 'f.bin', size: 10000000 }] }).length;
  }, max);
  await pick(largest + 1);
  await says('trop volumineux');
  await pick(largest);
  assertTrue(await page.isHidden('#file-error'), 'just small enough by itself');
  // The two together are what counts.
  await page.fill('#secret', 'x');
  await page.click('#submit-btn');
  await page.waitForSelector('#create-error:not(.hidden)');
  assertTrue((await page.textContent('#create-error')).includes('trop volumineux'), 'too much with this text');
  assertEq(0, sent, 'nothing left either');
  await page.fill('#secret', '');
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  assertEq(1, sent, 'the largest one allowed goes through');
  page.off('request', count);
  const p = await openLink(await page.inputValue('#share-link'));
  assertEq(largest, (await download(p)).bytes.length, 'and is read back whole');
  await p.close();
});

await test('a file can be taken back, and does not follow into the next secret', async () => {
  await page.goto(`${BASE}/index.php`);
  const one = { name: 'one.txt', mimeType: '', buffer: Buffer.from('1') };
  const required = () => page.evaluate(() => document.getElementById('secret').required);
  assertEq(true, await required(), 'a text is needed');
  assertTrue(await page.isVisible('#either'), 'or a file, says the form');
  await page.click('#submit-btn');
  const complaint = () => page.evaluate(() => document.getElementById('secret').validationMessage);
  assertEq('Ajoutez un texte ou un fichier.', await complaint(), 'neither: both are offered');
  await page.setInputFiles('#file', one);
  assertEq(false, await required(), 'not with a file');
  assertEq('', await complaint(), 'nothing left to complain about');
  assertTrue(await page.isHidden('#languages'), 'changing language would lose it');
  await page.click('.file-remove');
  assertEq(true, await required(), 'needed again once it is taken back');
  assertTrue(await page.isVisible('#languages'), 'the languages are back');
  await page.setInputFiles('#file', one);
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  await another(page);
  assertEq(0, await page.locator('#files li').count(), 'none left');
});

await test('a file fits a phone, whatever its name', async () => {
  const phone = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'de-DE', viewport: { width: 320, height: 640 } });
  const wide = (p) => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const p = await openLink(await plant({ text: '', name: `${'W'.repeat(300)}.exe`, bytes: [1] }), phone);
  assertTrue(await wide(p) <= 0, 'reading does not scroll sideways');
  assertTrue((await p.locator('.file-save').boundingBox()).height >= 44, 'a finger finds the button');
  const form = await phone.newPage();
  await login(form);
  await form.setInputFiles('#file', { name: `${'W'.repeat(100)}.txt`, mimeType: '', buffer: Buffer.from('1') });
  assertTrue(await form.evaluate(() => document.getElementById('file-field').scrollWidth <= document.getElementById('file-field').clientWidth), 'nor does the field');
  await phone.close();
});
