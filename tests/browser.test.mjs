// Browser tests: real cryptography and complete interface journeys.
//
// Two levels:
//   1. the functions of public/assets/js/crypto.js called directly,
//      without touching the DOM — this is the heart of the product, and
//      nothing else exercises it;
//   2. the end-to-end user journeys, from the creation form through to the
//      decrypted text shown to the reader.
//
// The report follows the presentation of the PHP tests, and the exit code is 0
// if and only if everything passes.

import { readdirSync } from 'node:fs';
import { browser, summary } from './browser/setup.mjs';

// Imported one after the other rather than as static imports, which would run them
// all at once: they share a session, and an instance.
const parts = [
  'crypto',
  'journeys',
  'writing',
  'reading',
  'rules',
  'open',
  'signing-in',
  'proxy',
  'attachment',
  'qr',
  'inventory',
  'without-script',
  'language',
  'theme',
  'menus',
  'phone',
  'about',
  'administration',
  'scenarios',
  'clients',
];
// A file left out of the list would be tests that silently never run.
const helpers = ['setup', 'scan', 'relay'];
const found = readdirSync(new URL('./browser/', import.meta.url)).map((file) => file.replace('.mjs', ''));
// From "run.sh --only".
const only = (process.env.STASHBIN_ONLY || '').split(',').filter(Boolean);
const wrong = [...found.filter((name) => ![...parts, ...helpers].includes(name)), ...[...parts, ...only].filter((name) => !found.includes(name))];
if (wrong.length > 0) throw new Error(`tests/browser/ and the list of its suite disagree about: ${wrong.join(', ')}`);

for (const part of parts.filter((name) => only.length === 0 || only.includes(name))) {
  await import(`./browser/${part}.mjs`);
}
await browser.close();
process.exit(summary());
