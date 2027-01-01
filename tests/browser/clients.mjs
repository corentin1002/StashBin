// clients/stash.py and clients/stash.ps1: what they send opens in a browser.
// clients/stash.php is in tests/api/basic.php, where PHP is.
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { BASE, assertEq, assertTrue, browser, group, login, readSecret, test } from './setup.mjs';
import { decode } from './scan.mjs';

group('Clients that need no PHP');

const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
const p = await own.newPage();
await login(p);
await p.goto(`${BASE}/tokens.php`);
await p.fill('#create-token input[name="name"]', 'clients');
await p.click('#create-token button');
const token = await p.inputValue('#token');

const folder = mkdtempSync(join(tmpdir(), 'clients-'));
const attached = join(folder, 'été.bin');
writeFileSync(attached, Buffer.from([0, 255, 13, 10]));

/** Runs a program and waits for it, without holding up our own server. */
function run([command, ...args], input = '', env = {}) {
  return new Promise((resolve) => {
    const child = spawn(command, args, {
      env: { ...process.env, STASHBIN_URL: BASE, STASHBIN_TOKEN: token, STASHBIN_USER: '', STASHBIN_PASS: '', ...env },
    });
    let [out, err] = ['', ''];
    // Or a character that arrives in two halves is lost, a block of a QR code often.
    for (const stream of [child.stdout, child.stderr]) stream.setEncoding('utf8');
    child.stdout.on('data', (data) => { out += data; });
    child.stderr.on('data', (data) => { err += data; });
    child.stdin.on('error', () => {});
    child.on('close', (code) => resolve({ code, out: out.trim(), err: err.trim() }));
    child.stdin.end(input);
  });
}

const POWERSHELL = ['/opt/powershell/pwsh', '-NoProfile', '-NonInteractive', '-File'];
const python = (...options) => ['python3', '/app/clients/stash.py', ...options.map(([name, value]) => (
  value === undefined ? `--${name}` : `--${name}=${value}`))];
const powershell = (...options) => [...POWERSHELL, '/app/clients/stash.ps1', ...options.flatMap(([name, value]) => (
  value === undefined ? [`-${name}`] : [`-${name}`, value]))];
const clients = { 'stash.py': python, 'stash.ps1': powershell };

const VECTOR = `
import base64, json, sys
sys.path.insert(0, '/app/clients')
import stash
v = json.load(open('/app/tests/vector-files.json'))
raw = lambda s: base64.urlsafe_b64decode(s + '=' * (-len(s) % 4))
p = v['payload']
files = [(f['name'], base64.b64decode(f['base64'])) for f in v['files']]
print(json.dumps({**stash.encrypt(v['text'], files, v['password'], raw(v['urlKey']), raw(p['salt']), raw(p['iv'])), 'proof': stash.link_proof(raw(v['urlKey']))}))
`;

const expected = () => {
  const { payload, linkProof } = JSON.parse(readFileSync('/app/tests/vector-files.json', 'utf8'));
  return { ...payload, proof: linkProof };
};

await test('each client encrypts exactly as the browser does', async () => {
  // The other direction, on the very same vector, is in attachment.mjs.
  const payload = expected();
  const got = await Promise.all([run(['python3', '-c', VECTOR]), run([...POWERSHELL, '/app/tests/clients/vector.ps1'])]);
  for (const [rank, name] of Object.keys(clients).entries()) {
    assertEq(JSON.stringify(payload), JSON.stringify(JSON.parse(got[rank].out || '{}')), `${name}: ${got[rank].err}`);
  }
});

await test('each client draws everything again for each secret', async () => {
  for (const [name, command] of Object.entries(clients)) {
    const [one, two] = await Promise.all([0, 1].map(() => run(command(['encrypt']), 'same text')));
    const parts = ({ out, err }) => { const { payload } = JSON.parse(out); return [payload.iv, payload.salt, payload.ct, ...err.split('\n')]; };
    const [a, b] = [parts(one), parts(two)];
    assertTrue(a.length === 4 && a[3].length === 43, `${name}: ${one.err}`);
    a.forEach((value, rank) => assertTrue(value !== b[rank], `${name}: ${['iv', 'salt', 'ct', 'key'][rank]} is new`));
  }
});

// As if the package were not installed, then the library neither.
const NO_PACKAGE = "import sys; sys.modules['cryptography'] = None\n";
const NO_LIBRARY = `${NO_PACKAGE}import ctypes
def absent(name, *rest): raise OSError(name)
ctypes.CDLL = absent
`;
// Loading the library of the system kills a program on macOS.
const MACOS = `${NO_PACKAGE}import ctypes.util, urllib.request  # before the pretence: on macOS they load modules of its own
def killed(name, *rest): print('killed'); sys.exit(9)
ctypes.CDLL = killed
sys.platform = 'darwin'
`;
const CLIENT = `
sys.path.insert(0, '/app/clients')
sys.argv = ['stash.py', '--encrypt']
import runpy
runpy.run_path('/app/clients/stash.py', run_name='__main__')
`;

await test('stash.py needs no package where the system has OpenSSL, and encrypts the same', async () => {
  const payload = expected();
  const { out, err } = await run(['python3', '-c', NO_PACKAGE + VECTOR]);
  assertEq(JSON.stringify(payload), JSON.stringify(JSON.parse(out || '{}')), `the same bytes: ${err}`);

  const sent = await run(['python3', '-c', NO_PACKAGE + CLIENT], 'été 🔐');
  assertEq(0, sent.code, sent.err);
  const answer = await (await fetch(`${BASE}/api.php`, {
    method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, body: sent.out,
  })).json();
  assertEq('été 🔐', await readSecret(own, `${BASE}/view.php?id=${answer.id}#${sent.err}`), 'opened in a browser');
});

await test('stash.py says what to install when nothing can encrypt, and never loads the library on macOS', async () => {
  for (const [where, setup] of Object.entries({ 'no library': NO_LIBRARY, macOS: MACOS })) {
    const { code, out, err } = await run(['python3', '-c', setup + CLIENT], 'x');
    assertEq('1 ', `${code} ${out}`, `${where}: it fails, and prints nothing to send`);
    assertTrue(err.includes('pip install cryptography') && !err.includes('Traceback'), `${where}: ${err}`);
  }
});

for (const [name, command] of Object.entries(clients)) {
  await test(`${name}: a text and a file are read in a browser, with the limits asked for`, async () => {
    const { code, out, err } = await run(
      command(['expire', '2099-01-31T18:00+01:00'], ['reads', '2'], ['file', attached], ['stdin'], ['json']),
      'été 🔐 "quoted" \\ l1\nl2\n',
      { STASHBIN_SECRET_PASS: 'clé partagée' },
    );
    assertEq(0, code, err);
    const links = JSON.parse(out);
    assertTrue(/\/delete\.php\?id=[\w-]{16}#[\w-]{24}$/.test(links.delete_link), `the deletion link: ${links.delete_link}`);
    const probe = await (await fetch(`${BASE}/api.php?id=${new URL(links.link).searchParams.get('id')}&meta=1`)).json();
    assertEq('{"burn":false,"pwd":true,"left":2}', JSON.stringify(probe), 'two reads, and a password');

    const reader = await own.newPage();
    await reader.goto(links.link);
    await reader.fill('#paste-password', 'clé partagée');
    await reader.click('#password-form button[type="submit"]');
    await reader.waitForSelector('#content:not(.hidden)');
    assertEq('été 🔐 "quoted" \\ l1\nl2\n', await reader.textContent('#secret-text'), 'the text, to the byte');
    const [saved] = await Promise.all([reader.waitForEvent('download'), reader.click('.file-save')]);
    assertEq('00ff0d0a', readFileSync(await saved.path()).toString('hex'), 'the file');
    await reader.close();
  });

  await test(`${name}: neither the key nor the secret leaves the machine, and nothing follows a redirection`, async () => {
    const seen = [];
    const server = createServer((req, res) => {
      let body = '';
      req.on('data', (data) => { body += data; });
      req.on('end', () => {
        seen.push({ url: req.url, authorization: req.headers.authorization, body });
        if (seen.length > 1) res.writeHead(302, { Location: '/elsewhere' }).end();
        else res.writeHead(201, { 'Content-Type': 'application/json' }).end('{"id":"abcdefghijklmnop","delete_token":"t"}');
      });
    });
    await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
    const there = { STASHBIN_URL: `http://127.0.0.1:${server.address().port}`, STASHBIN_SECRET_PASS: 'password-to-look-for' };
    const first = await run(command(['file', attached], ['stdin']), 'sentence-to-look-for', there);
    const moved = await run(command(), 'x', there);
    server.close();

    assertEq(0, first.code, first.err);
    const [{ url, authorization, body }] = seen;
    assertEq('/api.php', url, 'where it was sent');
    assertEq(`Bearer ${token}`, authorization, 'with the token');
    assertEq('idempotency_key,link_proof,payload', Object.keys(JSON.parse(body)).join(), 'nothing that was not asked for');
    for (const secret of [first.out.split('#')[1], 'sentence-to-look-for', 'password-to-look-for', 'bin', token]) {
      assertTrue(secret.length > 2 && !body.includes(secret), `not sent: ${secret}`);
    }
    assertEq(2, seen.length, 'the redirection is not followed');
    assertTrue(moved.code === 1 && moved.err.includes('Refused (HTTP 302)') && moved.err.includes('/elsewhere'), `and is reported: ${moved.err}`);
  });

  await test(`${name}: a secret whose link was lost on its way is found again, not created twice`, async () => {
    const seen = [];
    // In front of the instance: the first answer is lost, replaced by the error
    // page of a proxy, or cut short.
    const server = createServer((req, res) => {
      let body = '';
      req.on('data', (data) => { body += data; });
      req.on('end', async () => {
        const answer = await fetch(`${BASE}/api.php`, {
          method: 'POST', headers: { Authorization: req.headers.authorization, 'Content-Type': 'application/json' }, body,
        });
        const said = await answer.text();
        seen.push(JSON.parse(said).id);
        if (seen.length === 1) req.socket.destroy();
        else if (seen.length === 3) res.writeHead(504, { 'Content-Type': 'text/html' }).end('<h1>504</h1>');
        else if (seen.length === 5) {
          res.writeHead(201, { 'Content-Type': 'application/json', 'Content-Length': said.length });
          res.write(said.slice(0, 9), () => setTimeout(() => req.socket.destroy(), 50));
        } else res.writeHead(answer.status, { 'Content-Type': 'application/json' }).end(said);
      });
    });
    await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
    const there = { STASHBIN_URL: `http://127.0.0.1:${server.address().port}` };
    const cut = await run(command(), 'cut', there);
    const late = await run(command(), 'late', there);
    const short = await run(command(), 'short', there);
    server.close();
    assertEq('0 0 0', `${cut.code} ${late.code} ${short.code}`, `${cut.err} ${late.err} ${short.err}`);
    assertEq(6, seen.length, 'each sent twice');
    assertTrue([0, 2, 4].every((rank) => seen[rank] === seen[rank + 1]) && new Set(seen).size === 3, `one secret each: ${seen}`);
    for (const [text, { out }] of Object.entries({ cut, late, short })) {
      assertEq(text, await readSecret(own, out.replace(there.STASHBIN_URL, BASE)), 'the link opens it');
    }
  });

  await test(`${name}: it does not insist when it is refused`, async () => {
    // A wrong password sent twice would count as two failed sign-ins.
    let count = 0;
    const server = createServer((req, res) => {
      count++;
      req.resume().on('end', () => {
        res.writeHead(401, { 'Content-Type': 'application/json' }).end('{"code":"bad_credentials","error":"no"}');
      });
    });
    await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
    const { code, err } = await run(command(), 'x', { STASHBIN_URL: `http://127.0.0.1:${server.address().port}` });
    server.close();
    assertTrue(code === 1 && err.includes('Refused (HTTP 401): no'), err);
    assertEq(1, count, 'requests sent');
  });

  await test(`${name}: what it encrypts without sending is accepted as it is, and opens with the key`, async () => {
    const { code, out, err } = await run(command(['encrypt'], ['burn'], ['expire', '1h']), 's3cret', { STASHBIN_URL: '', STASHBIN_TOKEN: '' });
    assertEq(0, code, err);
    assertTrue(/^[\w-]{43}$/.test(err) && !out.includes(err), `the key, alone on the error output: ${err}`);
    const answer = await (await fetch(`${BASE}/api.php`, {
      method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' }, body: out,
    })).json();
    assertEq(1, answer.max_reads, `created: ${JSON.stringify(answer)}`);
    assertEq('s3cret', await readSecret(own, `${BASE}/view.php?id=${answer.id}#${err}`, { confirmBurn: true }), 'opened');
  });

  await test(`${name}: it says why it failed, and fails`, async () => {
    const calls = [
      ['Refused (HTTP 401)', [], 'x', { STASHBIN_TOKEN: 'stash_wrong' }],
      ['no token has', [], 'x', { STASHBIN_TOKEN: 'stash_a\nX: y' }],
      ['choose among: 1h', [['expire', '2h']], 'x'],
      ['time and zone', [['expire', '2027-01-31']], 'x'],
      ['time and zone', [['expire', '2099-02-31T18:00Z']], 'x'],
      ['100', [['reads', '1000']], 'x'],
      ['brun', [['brun']], 'x'],
      ['Could not read the file', [['file', join(folder, 'missing')]], 'x'],
      ['https://', [], 'x', { STASHBIN_URL: 'http://127.0.0.1.example.org' }],
      ['Could not reach', [], 'x', { STASHBIN_URL: 'http://127.0.0.1:9' }],
      ['The secret', [], ''],
      ['UTF-8', [], Buffer.from([0xff])],
      ['UTF-8', [['file', attached], ['stdin']], Buffer.from('mot de passe \xe9t\xe9', 'latin1')],
      // tests/clients/session.ps1 does it for stash.ps1, which takes one file from here.
      ...(name === 'stash.py' ? [['50 at most', Array(51).fill(['file', attached]), '']] : []),
      ['unknown lifetime', [['expire', '']], 'x'],
      ['Could not reach', [], 'x', { STASHBIN_URL: 'https://[bad' }],
    ];
    const got = await Promise.all(calls.map(([, options, input, env]) => run(command(...options), input, env)));
    for (const [rank, [reason]] of calls.entries()) {
      const { code, out, err } = got[rank];
      assertEq('1 ', `${code} ${out}`, `${reason}: exit code, and no link`);
      assertTrue(err.includes(reason), `"${reason}" expected in: ${err}`);
      assertTrue(err !== '' && !err.includes('Traceback') && !err.includes(token), `for a person to read: ${err}`);
    }
  });
}

for (const [name, command] of Object.entries(clients)) {
  await test(`${name}: it makes up a password, gives it apart from the link, and it opens the secret`, async () => {
    const [told, asked, none, ...refused] = await Promise.all([
      run(command(['generate', '12']), 'told'),
      run(command(['generate', '24'], ['json']), 'asked'),
      run(command(), 'none'),
      run(command(['generate', '11']), 'x'),
      run(command(['generate', '20']), 'x', { STASHBIN_SECRET_PASS: 'mine' }),
      run(command(['generate', '20'], ['encrypt']), 'x'),
    ]);
    const password = told.err.match(/^Password, .*: ([a-zA-Z2-9]{12})$/)?.[1];
    assertTrue(password && /^http\S+#\S+$/.test(told.out), `apart from the link: ${told.out} ${told.err}`);
    assertEq('told', await readSecret(own, told.out, { password }), 'read with it');
    const given = JSON.parse(asked.out || '{}');
    assertTrue(/^(?=.*[a-z])(?=.*[A-Z])(?=.*[2-9])[a-zA-Z2-9]{24}$/.test(given.password), `of each kind: ${asked.out} ${asked.err}`);
    assertEq('asked', await readSecret(own, given.link, { password: given.password }), 'read');
    assertEq('0 ', `${none.code} ${none.err}`, 'nothing of the sort otherwise');
    for (const { code, out, err } of refused) assertTrue(code === 1 && out === '' && /generate/i.test(err), `refused: ${err}`);
  });
}

/** What a secret encrypted here holds: nothing was sent. */
async function inside(sent) {
  const { payload } = JSON.parse(sent.out);
  const { out, err } = await run(['python3', '-c', `
import base64, hashlib, json, sys
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
raw = lambda s: base64.urlsafe_b64decode(s + '=' * (-len(s) % 4))
p, key = json.load(sys.stdin)
key = hashlib.pbkdf2_hmac('sha256', raw(key), raw(p['salt']), p['iter'], 32)
data = AESGCM(key).decrypt(raw(p['iv']), raw(p['ct']), b'stashbin:3')
print(data[4:4 + int.from_bytes(data[:4], 'big')].decode())
`], JSON.stringify([payload, sent.err.split('\n').pop()]));
  return JSON.parse(out || JSON.stringify(err));
}

for (const [name, command] of Object.entries(clients)) {
  await test(`${name}: with a file, what is on the standard input is not sent unless asked for`, async () => {
    const attach = (...more) => command(['file', attached], ['encrypt'], ...more);
    const [list, none, asked] = await Promise.all([run(attach(), 'the next one\n'), run(attach()), run(attach(['stdin']), 'with it')]);
    assertTrue(list.code === 1 && list.out === '' && /-stdin/i.test(list.err), `the rest of a list is refused: ${list.err}`);
    assertEq('', (await inside(none)).text, 'nothing there, nothing sent');
    assertEq('with it', (await inside(asked)).text, 'asked for');
    // A program that leaves it open, as some that start others do.
    const held = spawn(...(([first, ...rest]) => [first, rest])(attach()), { env: { ...process.env } });
    const said = await new Promise((resolve) => { held.stderr.once('data', (data) => resolve(String(data))); });
    assertTrue(said.includes('Waiting for the standard input'), `says what it waits for: ${said}`);
    held.stdin.end();
    assertEq(0, await new Promise((resolve) => { held.on('close', resolve); }), 'then goes on');
  });

  await test(`${name}: a proxy set on the machine never sees what is meant for this very machine`, async () => {
    const seen = [];
    const proxy = createServer((req, res) => { seen.push(req.url); res.writeHead(502).end(); });
    proxy.on('connect', (req, socket) => { seen.push(req.url); socket.end('HTTP/1.1 502 No\r\n\r\n'); });
    await new Promise((ready) => { proxy.listen(0, '127.0.0.1', ready); });
    const through = `http://127.0.0.1:${proxy.address().port}`;
    const sent = await run(command(), 'x', { http_proxy: through, HTTP_PROXY: through, no_proxy: '', NO_PROXY: '' });
    const else_ = await run(command(), 'x', { https_proxy: through, HTTPS_PROXY: through, no_proxy: '', NO_PROXY: '', STASHBIN_URL: 'https://example.invalid' });
    proxy.close();
    assertEq(0, sent.code, sent.err);
    assertEq(1, else_.code, 'another address goes through it');
    assertTrue(seen.length > 0 && seen.every((url) => url === 'example.invalid:443'), `asked of the proxy: ${seen}`);
  });
}

/** Types into a program that runs in a terminal, once it asks. */
const TYPING = `
import os, pty, sys, time
pid, fd = pty.fork()
if pid == 0:
    os.execvp(sys.argv[2], sys.argv[2:])
seen = b''
def read():
    global seen
    try: part = os.read(fd, 65536)
    except OSError: return False
    seen += part
    # PowerShell asks a terminal where the cursor is, and waits for the answer.
    for _ in range(part.count(b'\\x1b[6n')): os.write(fd, b'\\x1b[5;9R')
    return part != b''
while b'Secret:' not in seen and read(): pass
time.sleep(0.5)
os.write(fd, sys.argv[1].encode())
while read(): pass
sys.stdout.write(seen.decode(errors='replace'))
sys.exit(os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]))
`;

for (const [name, command] of Object.entries(clients)) {
  await test(`${name}: what is typed does not show, and a paste of several lines is refused rather than cut`, async () => {
    // Without -NonInteractive, or PowerShell refuses to ask.
    const typed = (text, ...options) => run(['python3', '-c', TYPING, text, ...command(...options).filter((word) => word !== '-NonInteractive')]);
    const [one, several, unfinished] = await Promise.all([typed('s3cret-typed\r'), typed('-----BEGIN KEY-----\rMIIB\r-----END KEY-----\r'), typed('first\rlast')]);
    assertTrue(one.code === 0 && !one.out.includes('s3cret-typed'), one.out);
    assertEq('s3cret-typed', await readSecret(own, one.out.match(/http\S+#[\w-]{43}/)[0]), 'to the letter');
    for (const { code, out } of [several, unfinished]) {
      assertTrue(code === 1 && /only\s+one\s+line/i.test(out) && !out.includes('#'), `refused: ${out}`);
    }
  });
}

await test('stash.py explains itself where Python would show a trace', async () => {
  const py = (shell, env = {}) => run(['sh', '-c', shell], 'x', env);
  const [closed, file, name, full] = await Promise.all([
    py('python3 /app/clients/stash.py <&-'),
    py(`python3 /app/clients/stash.py --encrypt --file=${attached} <&-`),
    py('STASHBIN_SECRET_PASS=$(printf "\\351") python3 /app/clients/stash.py'),
    py('python3 /app/clients/stash.py > /dev/full'),
  ]);
  assertTrue(closed.code === 1 && closed.err.startsWith('The secret is read'), `no standard input: ${closed.err}`);
  assertEq(0, file.code, `nor any need of it with a file: ${file.err}`);
  assertTrue(name.code === 1 && name.err === 'STASHBIN_SECRET_PASS is not UTF-8 text.', name.err);
  assertTrue(full.code === 1 && !full.err.includes('Traceback'), `a full disk: ${full.err}`);
  assertEq('x', await readSecret(own, full.err.match(/http\S+#[\w-]{43}/)?.[0] ?? ''), 'the link is not lost: the secret exists');
});

/** Reads lines of half blocks as a camera would read the terminal. */
function scanLines(lines) {
  const scale = 4;
  const side = lines[0].length * scale;
  const pixels = Array.from({ length: side * side }, (_, i) => {
    const [x, y] = [i % side, Math.floor(i / side)].map((v) => Math.floor(v / scale));
    const halves = '\u2580\u2584\u2588'.indexOf(lines[y >> 1]?.[x] ?? ' ') + 1;
    const shade = halves & (y % 2 ? 2 : 1) ? 0 : 255;
    return [shade, shade, shade, 255];
  }).flat();
  return decode(pixels, side, side);
}

for (const [name, command] of Object.entries(clients)) {
  await test(`${name}: the mark Windows puts before a text is left out`, async () => {
    const made = await run(command(), '\ufeffhunter2');
    assertEq('hunter2', await readSecret(own, made.out.trim()), made.err);
  });
}

await test('the QR codes the clients draw can be scanned, and are the same in each', async () => {
  const codes = JSON.parse(readFileSync('/app/tests/vector-qr.json', 'utf8'));
  for (const { text, lines } of codes) assertEq(text, scanLines(lines), `${text.length} characters`);
  const drawn = await run(['python3', '-c', `
import json, sys
sys.path.insert(0, '/app/clients')
import stash
print(all(stash.qr_lines(c['text']) == c['lines'] for c in json.load(open('/app/tests/vector-qr.json'))), stash.qr_lines('x' * 272))
`]);
  assertEq('True []', drawn.out, `stash.py, and nothing for a text too long: ${drawn.err}`);
  const other = await run([...POWERSHELL, '/app/tests/clients/vector.ps1', '-Qr']);
  assertEq('same', other.out, `stash.ps1: ${other.err}`);
});

for (const [name, command] of Object.entries(clients)) {
  await test(`${name}: in a terminal the link comes with its QR code, and a program gets the link alone`, async () => {
    const inTerminal = (columns, ...options) => run(['script', '-qec', `stty cols ${columns} rows 40; printf x | ${command(...options).join(' ')}`, '/dev/null']);
    const [captured, wide, narrow, json] = await Promise.all([
      run(command(), 'x'), inTerminal(100), inTerminal(40), inTerminal(100, ['json'])]);
    assertTrue(/^\S+#[\w-]{43}$/.test(captured.out), `one line for a program: ${captured.out}`);
    const lines = wide.out.replace(/\x1b\[[\d;?]*[a-zA-Z]/g, '').split(/\r?\n/);
    const link = lines.find((line) => line.includes('#')).trim();
    assertEq(link, scanLines(lines.filter((line) => /[\u2580\u2584\u2588]/.test(line) || /^ {40,}$/.test(line))), 'the code opens that link');
    assertTrue(!/\u2588/.test(narrow.out) && narrow.out.includes('#'), 'the link alone in a terminal too narrow');
    assertTrue(!/\u2588/.test(json.out), 'nor any code in JSON');
  });
}

await test('stash.ps1 takes its secret from the pipeline of a PowerShell session, and several files at once', async () => {
  const { code, out, err } = await run([...POWERSHELL, '/app/tests/clients/session.ps1']);
  assertTrue(code === 0 && out.endsWith('Everything passes.'), `${out}\n${err}`);
});

await test('the three clients offer the same options', async () => {
  const documented = (file, form) => [...new Set([...readFileSync(`/app/clients/${file}`, 'utf8').matchAll(form)]
    .map((m) => m[1].toLowerCase()))].sort().join();
  const expected = 'burn,encrypt,expire,file,generate,help,json,reads,stdin';
  assertEq(expected, documented('stash.php', /^\/\/ {3}--(\w+)/gm), 'stash.php');
  assertEq(expected, documented('stash.py', /^ {2}--(\w+)/gm), 'stash.py');
  assertEq(`${expected},text`, documented('stash.ps1', /^\.PARAMETER (\w+)/gm), 'stash.ps1, whose text is a parameter too');
});

await own.close();
