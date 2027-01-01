// What happens to a secret on its author's side, before and after it is sent.
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright';
import {
  BASE, assertEq, assertTrue, chromiumTest, context, createSecret, group, login, page, readSecret, test,
} from './setup.mjs';

group('Writing a secret');

await test('each button that copies or shows says what', async () => {
  await createSecret(page, { text: 'nommés', password: 'x' });
  for (const name of ['Copier Lien de partage', 'Copier Mot de passe', 'Afficher Mot de passe']) {
    assertEq(1, await page.locator('#result').getByRole('button', { name, exact: true }).count(), name);
  }
});
