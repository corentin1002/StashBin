// Behind a proxy that ends HTTPS: what browsers do with the redirect and its
// cookie, which no PHP test can tell. The instance is the one of rules.mjs, which
// trusts its proxy.
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync } from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import { networkInterfaces, tmpdir } from 'node:os';
import { PASS, USER, assertEq, assertTrue, browser, group, test } from './setup.mjs';

const ruled = new URL(process.env.STASHBIN_RULED_URL || 'http://127.0.0.1:8098');
// An address of this machine that is not a loopback one: those are left alone.
const host = Object.values(networkInterfaces()).flat().find((at) => at.family === 'IPv4' && !at.internal).address;

const dir = mkdtempSync(`${tmpdir()}/proxy-`);
execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=proxy',
  '-keyout', `${dir}/key.pem`, '-out', `${dir}/cert.pem`], { stdio: 'ignore' });

// Says it is on HTTPS, or does not, as nginx when nobody told it to.
let announces = true;
const pass = (secure) => (req, res) => {
  const headers = { ...req.headers, 'x-forwarded-for': '203.0.113.9' };
  if (secure && announces) headers['x-forwarded-proto'] = 'https';
  req.pipe(http.request({ host: ruled.hostname, port: ruled.port, path: req.url, method: req.method, headers }, (got) => {
    res.writeHead(got.statusCode, got.rawHeaders);
    got.pipe(res);
  }).on('error', () => res.destroy()));
};
const secure = https.createServer({ key: readFileSync(`${dir}/key.pem`), cert: readFileSync(`${dir}/cert.pem`) }, pass(true));
const plain = http.createServer(pass(false));
await new Promise((done) => secure.listen(443, host, done));
await new Promise((done) => plain.listen(8097, host, done));

const visit = async () => {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR' });
  return { own, p: await own.newPage() };
};
const signIn = async (p) => {
  await p.goto(`https://${host}/login.php`);
  await p.fill('input[name="username"]', USER);
  await p.fill('input[name="password"]', PASS);
  await Promise.all([p.waitForURL('**/index.php'), p.click('button[type="submit"]')]);
};

group('Behind a proxy');

await test('plain HTTP leads to HTTPS once an administrator came that way', async () => {
  const { own, p } = await visit();
  await p.goto(`http://${host}:8097/about.php`);
  assertEq('http:', new URL(p.url()).protocol, 'not before');
  await signIn(p);
  const other = await visit();
  for (const time of ['first', 'second']) {
    await other.p.goto(`http://${host}:8097/about.php#kept`);
    assertEq(`https://${host}/about.php#kept`, other.p.url(), `${time} time, fragment included`);
  }
  await other.own.close();
  await own.close();
});

await test('a proxy that stops announcing HTTPS locks nobody out', async () => {
  announces = false;
  const { own, p } = await visit();
  await p.goto(`https://${host}/about.php`);
  assertTrue(await p.locator('h1').isVisible(), 'a visitor gets the page');
  await signIn(p);
  await p.goto(`https://${host}/admin.php`);
  assertTrue(await p.locator('#verdict').isVisible(), 'the administrator reaches the page that says what is wrong');
  await p.goto(`http://${host}:8097/about.php`);
  assertEq('http:', new URL(p.url()).protocol, 'and nobody is redirected any more');
  await own.close();
});

secure.close();
plain.close();
