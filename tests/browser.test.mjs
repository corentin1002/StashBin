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

import { browser, summary } from './browser/setup.mjs';

// One after the other rather than as static imports, which would run them all at
// once: they share a session, and an instance.
for (const part of [
  'crypto',
  'journeys',
  'rules',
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
]) {
  await import(`./browser/${part}.mjs`);
}
await browser.close();
process.exit(summary());
