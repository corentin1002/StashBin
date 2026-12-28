// Attaching a file: what leaves the browser, and what a hostile one can do to
// whoever opens the link.
import { readFileSync } from 'node:fs';
import { BASE, assertEq, assertTrue, browser, context, createSecret, group, lab, login, page, readSecret, statusSays, test } from './setup.mjs';

await lab.evaluate(async () => { globalThis.bundle = await import('/assets/js/bundle.js'); });

const ODD_BYTES = Buffer.from([0, 255, 13, 10, 0, 239, 187, 191, 128, 1]);

/** Sends a content that our own page would never have written, as an attacker with an account can. */
async function plant(content, { burn = false } = {}) {
  await page.goto(`${BASE}/index.php`);
  return page.evaluate(async ({ text, name, bytes, burn: once }) => {
    const { seal } = await import('/assets/js/bundle.js');
    const { urlKey, payload } = await seal({ text, file: name === undefined ? null : { name, bytes: new Uint8Array(bytes) } }, '');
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

async function download(p) {
  const [file] = await Promise.all([p.waitForEvent('download'), p.click('#file-save')]);
  return { name: file.suggestedFilename(), bytes: readFileSync(await file.path()) };
}

group('Attached file — what is encrypted');

await test('a text and a file come back unchanged, by the format the README gives', async () => {
  // Decrypted here by Node rather than by the code that encrypted.
  const { payload, urlKey } = await lab.evaluate((bytes) => bundle.seal(
    { text: 'été 🔐', file: { name: 'clé.pem', bytes: new Uint8Array(bytes) } }, 'phrase'
  ), [...ODD_BYTES]);
  const raw = (s) => Buffer.from(s, 'base64url');
  const base = await crypto.subtle.importKey('raw', Buffer.concat([raw(urlKey), Buffer.from('phrase')]), 'PBKDF2', false, ['deriveKey']);
  const key = await crypto.subtle.deriveKey(
    { name: 'PBKDF2', salt: raw(payload.salt), iterations: payload.iter, hash: 'SHA-256' }, base, { name: 'AES-GCM', length: 256 }, false, ['decrypt']
  );
  const plain = Buffer.from(await crypto.subtle.decrypt(
    { name: 'AES-GCM', iv: raw(payload.iv), additionalData: Buffer.from('stashbin:2') }, key, raw(payload.ct)
  ));
  const length = plain.readUInt32BE(0);
  assertEq('{"text":"été 🔐","name":"clé.pem"}', plain.subarray(4, 4 + length).toString(), 'the header');
  assertTrue(ODD_BYTES.equals(plain.subarray(4 + length)), 'then the bytes of the file');
  assertEq('ct,iter,iv,pwd,salt,v', Object.keys(payload).sort().join(), 'and the payload says nothing more');
});

await test('one format cannot be passed off as the other', async () => {
  const refused = await lab.evaluate(async () => {
    const fails = (promise) => promise.then(() => false, () => true);
    const two = await bundle.seal({ text: 'x', file: null }, '');
    const one = await encryptText('x', '');
    return [await fails(decryptPayload(two.payload, two.urlKey, '')), await fails(bundle.open(one.payload, one.urlKey, ''))];
  });
  assertEq('true,true', refused.join(), 'both refused');
});

await test('a content that makes no sense is refused as a whole', async () => {
  const codes = await lab.evaluate(async () => {
    const seal = async (bytes) => {
      const [k, salt, iv] = [32, 16, 12].map((n) => crypto.getRandomValues(new Uint8Array(n)));
      const key = await deriveKey(k, '', salt, 1);
      const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv, additionalData: new TextEncoder().encode('stashbin:2') }, key, bytes);
      return bundle.open({ v: 2, iv: b64encode(iv), salt: b64encode(salt), iter: 1, pwd: 0, ct: b64encode(ct) }, b64encode(k), '')
        .then((opened) => `opened ${JSON.stringify(opened)}`, (err) => err.code);
    };
    const packed = (header, after = []) => {
      const h = typeof header === 'string' ? new TextEncoder().encode(header) : header;
      return new Uint8Array([0, 0, h.length >> 8, h.length & 255, ...h, ...after]);
    };
    return Promise.all([
      new Uint8Array(0), new Uint8Array([0, 0, 0]), new Uint8Array([255, 255, 255, 255, 123, 125]), new Uint8Array([0, 0, 0, 9, 123, 125]),
      packed('not json'), packed('null'), packed('[]'), packed('{}'), packed('{"text":1}'), packed(new Uint8Array([34, 255, 34])),
      packed('{"text":"x"}', [1]), packed('{"text":"x","name":null}', [1]), packed('{"text":"x","name":["a"]}', [1]),
    ].map(seal));
  });
  assertEq('damaged', [...new Set(codes)].join(' | '), 'every one of them');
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
  assertEq('name-to-look-for.p12', await reader.textContent('#file-name'), 'the name shown');
  assertTrue(await reader.isHidden('#file-risky'), 'nothing alarming about it');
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
  await p.click('#reveal-btn');
  await p.waitForSelector('#password-prompt:not(.hidden)');
  await p.fill('#paste-password', 'wrong');
  await p.click('#password-form button[type="submit"]');
  await p.waitForSelector('#decrypt-error:not(.hidden)');
  assertTrue(await p.isHidden('#file-content'), 'nothing of the file before the password');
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
  assertEq('.._<b>x<_b>lmth.html'.replace(/[<>]/g, '_'), await p.textContent('#file-name'), 'a harmless name');
  assertEq(0, await p.locator('#content b, #content img').count(), 'no markup of theirs in the page');
  assertTrue(await p.isVisible('#file-risky'), 'the firm warning');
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
  const answer = await page.evaluate(async (i) => { const r = await fetch(`api.php?id=${i}`); return [r.status, (await r.json()).code]; }, id);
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
  await p.evaluate(() => { for (let i = 0; i < 2; i += 1) document.querySelector('#password-form button').click(); });
  await p.waitForSelector('#content:not(.hidden)');
  await p.waitForTimeout(1500);
  let saved = 0;
  p.on('download', () => { saved += 1; });
  await p.click('#file-save');
  await p.waitForTimeout(500);
  assertEq(1, saved, 'files saved');
  await p.close();
});

await test('a secret that opens on nonsense is said to be damaged, password or not', async () => {
  for (const password of ['', 'phrase']) {
    await page.goto(`${BASE}/index.php`);
    const link = await page.evaluate(async (pass) => {
      const { seal } = await import('/assets/js/bundle.js');
      const { urlKey, payload } = await seal({ text: 42, file: null }, pass);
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
  let sent = 0;
  const count = (req) => { if (req.method() === 'POST') sent += 1; };
  page.on('request', count);
  const max = Number(await page.getAttribute('#file', 'data-max'));
  const pick = (size) => page.setInputFiles('#file', { name: 'f.bin', mimeType: '', buffer: Buffer.alloc(size, 7) });
  const says = async (words) => {
    assertTrue((await page.textContent('#file-error')).includes(words), `says: ${words}`);
    await page.click('#submit-btn');
    assertTrue(await page.isVisible('#create-form'), 'still on the form');
  };
  await pick(0);
  await says('vide');
  await pick(max);
  await says('1,4 Mio au plus');
  assertEq(0, sent, 'nothing left');

  // To the byte: what is accepted when picked is accepted when sent.
  const largest = await page.evaluate(async (m) => {
    const { contentLimit } = await import('/assets/js/bundle.js');
    return contentLimit(m) - JSON.stringify({ text: '', name: 'f.bin' }).length;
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
  await page.click('#file-remove');
  assertEq(true, await required(), 'needed again once it is taken back');
  assertTrue(await page.isVisible('#languages'), 'the languages are back');
  await page.setInputFiles('#file', one);
  await page.click('#submit-btn');
  await page.waitForSelector('#result:not(.hidden)', { timeout: 20000 });
  await page.click('#new-paste');
  assertEq(0, await page.evaluate(() => document.getElementById('file').files.length), 'none left');
  assertTrue(await page.isHidden('#file-remove'), 'nor a button to take it back');
});

await test('a file fits a phone, whatever its name', async () => {
  const phone = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'de-DE', viewport: { width: 320, height: 640 } });
  const wide = (p) => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  const p = await openLink(await plant({ text: '', name: `${'W'.repeat(300)}.exe`, bytes: [1] }), phone);
  assertTrue(await wide(p) <= 0, 'reading does not scroll sideways');
  assertTrue((await p.locator('#file-save').boundingBox()).height >= 44, 'a finger finds the button');
  const form = await phone.newPage();
  await login(form);
  await form.setInputFiles('#file', { name: `${'W'.repeat(100)}.txt`, mimeType: '', buffer: Buffer.from('1') });
  assertTrue(await form.evaluate(() => document.getElementById('file-field').scrollWidth <= document.getElementById('file-field').clientWidth), 'nor does the field');
  await phone.close();
});
