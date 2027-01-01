// People at work: each scenario is a story from beginning to end, with somebody
// different behind each browser. They only use what is written on the screen,
// the labels, the buttons and the messages, never an identifier of ours: a
// label that no longer says what it does fails here.
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import {
  BASE,
  ENGINE,
  PASS,
  USER,
  assertEq,
  assertTrue,
  browser,
  group,
  test,
} from './setup.mjs';
import { scan } from './scan.mjs';

group('Scenarios — people at work');

const FIRST_PASSWORD = 'premier mot de passe';
const phone = { viewport: { width: 360, height: 740 }, isMobile: true, hasTouch: true };

const people = [];

/** Somebody with a browser of their own. */
async function somebody(options = {}) {
  const own = await browser.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', ...options });
  own.setDefaultTimeout(15000);
  people.push(own);
  return own.newPage();
}

const see = (p, words) => p.getByText(words).filter({ visible: true }).first().waitFor();
const press = (p, name) => p.getByRole('button', { name, exact: true }).click();
// The first one: the bar at the top, when the page says it as well.
const follow = (p, name) => p.getByRole('link', { name, exact: true }).first().click();
const unfold = (p, words) => p.locator('summary', { hasText: words }).click();
const identifier = (link) => new URL(link).searchParams.get('id');
const entry = (p, link) => p.getByRole('article', { name: identifier(link), exact: true });

async function signIn(p, name, password) {
  await p.goto(`${BASE}/`);
  await p.getByLabel('Utilisateur').fill(name);
  await p.getByRole('textbox', { name: 'Mot de passe' }).fill(password);
  await press(p, 'Se connecter');
}

async function administrator() {
  const p = await somebody();
  await signIn(p, USER, PASS);
  await p.getByRole('heading', { name: 'Nouveau secret' }).waitFor();
  return p;
}

/** An administrator invites them, and they choose their password. */
async function hire(name) {
  const admin = await administrator();
  await follow(admin, 'Administration');
  await follow(admin, 'Invitations');
  await admin.getByRole('textbox', { name: 'Utilisateur' }).fill(name);
  await press(admin, 'Créer l’utilisateur');
  const invitation = await admin.getByRole('textbox', { name: `Lien à transmettre à ${name}` }).inputValue();

  const p = await somebody();
  await choosePassword(p, invitation, FIRST_PASSWORD);
  await see(p, `Connectez-vous avec le nom d’utilisateur «\u00A0${name}\u00A0»`);
  await follow(p, 'Se connecter');
  await p.getByLabel('Utilisateur').fill(name);
  await p.getByRole('textbox', { name: 'Mot de passe' }).fill(FIRST_PASSWORD);
  await press(p, 'Se connecter');
  await p.getByRole('heading', { name: 'Nouveau secret' }).waitFor();
  return { p, admin };
}

async function choosePassword(p, invitation, password) {
  await p.goto(invitation);
  await p.getByRole('textbox', { name: 'Nouveau mot de passe' }).fill(password);
  await p.getByRole('textbox', { name: 'Confirmer le mot de passe' }).fill(password);
  await press(p, 'Enregistrer le mot de passe');
}

/** Writes a secret on the page in front of them, and returns the link given. */
async function send(p, text, { reads = null, password = null, file = null } = {}) {
  await p.getByRole('textbox', { name: 'Texte' }).fill(text);
  if (reads) await p.getByLabel('Nombre de lectures').first().selectOption({ label: reads });
  if (password) await p.getByRole('textbox', { name: 'Mot de passe (facultatif)' }).fill(password);
  if (file) {
    const [chooser] = await Promise.all([p.waitForEvent('filechooser'), press(p, 'Ajouter des fichiers')]);
    await chooser.setFiles(file);
  }
  await press(p, 'Chiffrer et créer le lien');
  await see(p, 'Secret créé.');
  return p.getByRole('textbox', { name: 'Lien de partage', exact: true }).inputValue();
}

async function account(admin, name) {
  await follow(admin, 'Administration');
  await follow(admin, 'Utilisateurs');
  await unfold(admin, name);
}

/** One story. The browsers it opened are closed whatever happens. */
function scenario(name, story) {
  return test(name, async () => {
    try {
      await story();
    } finally {
      await Promise.all(people.splice(0).map((own) => own.close()));
    }
  });
}

await scenario('first day: Camille is invited, and sends a password to a customer who reads it on a phone, in German', async () => {
  const { p: camille, admin } = await hire('camille');
  const link = await send(camille, 'Accès au wiki : tulipe-42');

  const customer = await somebody({ ...phone, locale: 'de-DE' });
  await customer.goto(link);
  await see(customer, 'Ein Geheimnis wurde mit Ihnen geteilt');
  await press(customer, 'Geheimnis anzeigen');
  await see(customer, 'Accès au wiki : tulipe-42');

  await follow(camille, 'Mes secrets');
  await entry(camille, link).getByText('Détruit après ouverture').waitFor();

  // Her administrator knows that there is one, and nothing else about it.
  await account(admin, 'camille');
  await see(admin, 'Secrets\u00A0: 0 actifs, 1 au total');
  assertTrue(!(await admin.content()).includes(identifier(link)), 'the administrator is not told which');
});

await scenario('a colleague at the next desk scans the code and mistypes the password; whoever photographed it comes too late', async () => {
  const { p: bruno } = await hire('bruno');
  await send(bruno, 'code du coffre : 7319', { reads: '1 seule', password: 'dit à voix haute' });
  await unfold(bruno, 'QR code, pour quelqu’un à côté de vous');
  const scanned = await scan(bruno);

  const neighbour = await somebody(phone);
  await neighbour.goto(scanned);
  await see(neighbour, 'détruit dès sa lecture');
  await neighbour.getByRole('textbox', { name: 'Mot de passe' }).fill('dit a voix haute');
  await press(neighbour, 'Afficher le secret');
  await see(neighbour, 'Mot de passe incorrect.');
  await neighbour.getByRole('textbox', { name: 'Mot de passe' }).fill('dit à voix haute');
  await press(neighbour, 'Afficher le secret');
  await see(neighbour, 'code du coffre : 7319');

  const photographer = await somebody(phone);
  await photographer.goto(scanned);
  await see(photographer, 'Ce secret n’existe pas ou plus');

  await follow(bruno, 'Mes secrets');
  const line = entry(bruno, scanned);
  await line.getByText('Détruit après ouverture').waitFor();
  await line.locator('.row > summary').click();
  await line.getByText('Lien rejoué, secret déjà disparu').waitFor();
});

await scenario('sent to the wrong person: it is taken back before being read, and sent again to the right one', async () => {
  const { p: denis } = await hire('denis');
  const mistake = await send(denis, 'salaire de Denis');
  await follow(denis, 'Mes secrets');
  await entry(denis, mistake).getByText('Jamais ouvert').waitFor();
  await entry(denis, mistake).locator('.row > summary').click();
  await entry(denis, mistake).getByRole('button', { name: 'Supprimer' }).click();
  await see(denis, 'Secret supprimé');

  const stranger = await somebody();
  await stranger.goto(mistake);
  await see(stranger, 'Ce secret n’existe pas ou plus');
  assertTrue(!(await stranger.content()).includes('salaire'), 'nothing of it is left to read');

  await follow(denis, 'Nouveau secret');
  const link = await send(denis, 'salaire de Denis');
  const accountant = await somebody();
  await accountant.goto(link);
  await press(accountant, 'Afficher le secret');
  await see(accountant, 'salaire de Denis');
});

await scenario('a certificate for two colleagues: both save it, and the third is told to ask for it', async () => {
  const { p: emma } = await hire('emma');
  const certificate = Buffer.from('-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n');
  const link = await send(emma, 'À installer avant vendredi', {
    reads: '2', file: { name: 'intranet.pem', mimeType: 'application/x-pem-file', buffer: certificate },
  });

  for (const announced of ['encore être lu 2 fois', 'détruit dès sa lecture']) {
    const colleague = await somebody();
    await colleague.goto(link);
    await see(colleague, announced);
    await press(colleague, 'Afficher le secret');
    await see(colleague, 'À installer avant vendredi');
    await see(colleague, 'intranet.pem');
    const [saved] = await Promise.all([colleague.waitForEvent('download'), press(colleague, 'Télécharger intranet.pem')]);
    assertEq(certificate.toString(), readFileSync(await saved.path(), 'utf8'), 'the certificate, unchanged');
  }

  const late = await somebody();
  await late.goto(link);
  await see(late, 'Demandez-en un nouveau à l’expéditeur');
});

await scenario('a messaging application cuts the link: the customer is told so, and the whole link still works', async () => {
  const { p: fanny } = await hire('fanny');
  const link = await send(fanny, 'à lire une seule fois', { reads: '1 seule' });
  const customer = await somebody(phone);
  await customer.goto(link.slice(0, -6));
  await see(customer, 'Lien abîmé');
  await see(customer, 'Le secret n’a pas été touché');

  // Pasted in the same tab: only what follows the # differs.
  await customer.goto(link);
  await press(customer, 'Afficher le secret');
  await see(customer, 'à lire une seule fois');
});

await scenario('somebody in a hurry forgets the text, then presses twice: one secret is created, not two', async () => {
  const { p: gaspard } = await hire('gaspard');
  await press(gaspard, 'Chiffrer et créer le lien');
  assertTrue(await gaspard.getByRole('button', { name: 'Chiffrer et créer le lien' }).isVisible(), 'an empty form goes nowhere');
  await gaspard.getByRole('textbox', { name: 'Texte' }).fill('vite');
  await gaspard.getByRole('button', { name: 'Chiffrer et créer le lien' }).dblclick();
  await see(gaspard, 'Secret créé.');
  await follow(gaspard, 'Mes secrets');
  await see(gaspard, 'Jamais ouvert');
  assertEq(1, await gaspard.getByRole('article').count(), 'secrets in the list');
});

await scenario('somebody who uses no mouse signs in, sends a secret and copies its link', async () => {
  const { p: old } = await hire('helene');
  await old.close();
  const helene = await somebody();
  const typeIn = async (words) => helene.keyboard.type(words);
  /** Tab until what has the keyboard goes by this name. */
  const reach = async (name) => {
    for (let i = 0; i < 40; i++) {
      const current = await helene.evaluate(() => {
        const el = document.activeElement;
        return (el.getAttribute('aria-label') ?? el.labels?.[0]?.firstChild.textContent ?? el.textContent).trim();
      });
      if (current === name) return;
      await helene.keyboard.press('Tab');
    }
    throw new Error(`"${name}" cannot be reached with the Tab key`);
  };
  await helene.goto(`${BASE}/`);
  // The page puts the keyboard where it starts.
  await typeIn('helene');
  await reach('Mot de passe');
  await typeIn(FIRST_PASSWORD);
  await helene.keyboard.press('Enter');
  await helene.getByRole('heading', { name: 'Nouveau secret' }).waitFor();
  // The button cannot have the keyboard until the script enables it.
  await helene.waitForLoadState();
  await reach('Texte');
  await typeIn('sans souris');
  await reach('Chiffrer et créer le lien');
  await helene.keyboard.press('Enter');
  await see(helene, 'Secret créé.');
  await reach('Copier');
  await reach('QR code, pour quelqu’un à côté de vous');
  await helene.keyboard.press('Enter');
  const link = await helene.getByRole('textbox', { name: 'Lien de partage', exact: true }).inputValue();
  assertEq(link, await scan(helene), 'the code opens from the keyboard too');
});

await scenario('a password made up for a customer: it goes by another way than the link, and the link alone opens nothing', async () => {
  const { p: karim } = await hire('karim');
  if (ENGINE === 'chromium') await karim.context().grantPermissions(['clipboard-read', 'clipboard-write']);
  await karim.getByRole('textbox', { name: 'Texte' }).fill('accès au serveur : saule-19');
  // Whoever has the link and no password would use up the only read.
  await karim.getByLabel('Nombre de lectures').first().selectOption({ label: 'Sans limite' });
  await press(karim, 'Générer un mot de passe');
  await karim.getByRole('slider', { name: 'Longueur' }).fill('16');
  await karim.getByLabel('Symboles').check();
  await press(karim, 'Chiffrer et créer le lien');
  await see(karim, 'Secret créé.');
  const link = await karim.getByRole('textbox', { name: 'Lien de partage', exact: true }).inputValue();

  // Pasted into a message.
  await see(karim, 'Envoyez-le par un autre moyen que le lien');
  await karim.getByRole('button', { name: 'Copier Mot de passe', exact: true }).click();
  await see(karim, 'Copié ✔');
  const message = await karim.context().newPage();
  await message.setContent('<textarea aria-label="SMS"></textarea>');
  await message.getByLabel('SMS').focus();
  await message.keyboard.press('Control+V');
  await message.waitForFunction(() => document.querySelector('textarea').value !== '');
  const received = await message.getByLabel('SMS').inputValue();
  assertEq(16, received.length, 'as long as asked');

  const intruder = await somebody();
  await intruder.goto(link);
  await intruder.getByRole('textbox', { name: 'Mot de passe' }).fill('123456');
  await press(intruder, 'Afficher le secret');
  await see(intruder, 'Mot de passe incorrect.');
  assertTrue(!(await intruder.content()).includes('saule-19'), 'the link alone opens nothing');

  const customer = await somebody(phone);
  await customer.goto(link);
  await customer.getByRole('textbox', { name: 'Mot de passe' }).fill(received);
  await press(customer, 'Afficher le secret');
  await see(customer, 'accès au serveur : saule-19');
});

await scenario('a script sends secrets for Lina: the customer reads one, she finds it in her list, then takes its token back', async () => {
  const { p: lina } = await hire('lina');
  await unfold(lina, 'lina');
  await follow(lina, 'Tokens d’API');
  await lina.getByLabel('Nom').fill('sauvegarde de nuit');
  await press(lina, 'Créer le token');
  const token = await lina.getByRole('textbox', { name: 'Token «\u00A0sauvegarde de nuit\u00A0»' }).inputValue();
  const script = (text) => spawnSync('python3', ['/app/clients/stash.py', '--burn', '--generate=20'], {
    input: text, encoding: 'utf8', timeout: 30000, env: { ...process.env, STASHBIN_URL: BASE, STASHBIN_TOKEN: token, STASHBIN_USER: '', STASHBIN_PASS: '' },
  });
  const sent = script('sauvegarde : pin-parasol');
  const link = sent.stdout.trim();

  const customer = await somebody(phone);
  await customer.goto(link);
  await customer.getByRole('textbox', { name: 'Mot de passe' }).fill(sent.stderr.trim().split(': ').pop());
  await press(customer, 'Afficher le secret');
  await see(customer, 'sauvegarde : pin-parasol');

  await follow(lina, 'Mes secrets');
  await entry(lina, link).getByText('Détruit après ouverture').waitFor();
  await unfold(lina, 'lina');
  await follow(lina, 'Tokens d’API');
  await press(lina, 'Révoquer');
  await lina.getByRole('alertdialog').getByRole('button', { name: 'Révoquer' }).click();
  await see(lina, 'Token révoqué');
  const late = script('trop tard');
  assertEq('1 ', `${late.status} ${late.stdout.trim()}`, 'the script creates nothing more');
});

await scenario('a forgotten password: the administrator hands out a link, and the browser left open elsewhere is signed out', async () => {
  const { p: atHome, admin } = await hire('ines');
  const ines = await somebody();
  await signIn(ines, 'ines', 'je ne sais plus');
  await see(ines, 'Identifiants incorrects.');

  await account(admin, 'ines');
  await press(admin, 'Réinitialiser le mot de passe');
  const reset = await admin.getByRole('textbox', { name: 'Lien à transmettre à ines' }).inputValue();
  await choosePassword(ines, reset, 'celui-ci je le retiens');
  await see(ines, 'Mot de passe enregistré');
  await signIn(ines, 'ines', 'celui-ci je le retiens');
  await ines.getByRole('heading', { name: 'Nouveau secret' }).waitFor();

  await follow(atHome, 'Mes secrets');
  await atHome.getByRole('heading', { name: 'Connexion' }).waitFor();
});

await scenario('somebody leaves while writing: nothing more goes out, what was sent still opens, and coming back works', async () => {
  const { p: jules, admin } = await hire('jules');
  if (ENGINE === 'chromium') await jules.context().grantPermissions(['clipboard-read', 'clipboard-write']);
  const link = await send(jules, 'envoyé avant de partir', { reads: 'Sans limite' });
  await press(jules, 'Copier Lien de partage');
  await see(jules, 'Copié ✔');
  await press(jules, 'Créer un autre secret');
  await jules.getByRole('textbox', { name: 'Texte' }).fill('écrit trop tard');

  await account(admin, 'jules');
  await press(admin, 'Désactiver');
  await see(admin, 'Compte jules désactivé');

  await press(jules, 'Chiffrer et créer le lien');
  await see(jules, 'Votre session a expiré');
  assertEq('écrit trop tard', await jules.getByRole('textbox', { name: 'Texte' }).inputValue(), 'the text is still there to copy');

  const customer = await somebody();
  await customer.goto(link);
  await see(customer, 'envoyé avant de partir');

  const again = await somebody();
  await signIn(again, 'jules', FIRST_PASSWORD);
  await see(again, 'Identifiants incorrects.');
  await unfold(admin, 'jules');
  await press(admin, 'Réactiver');
  await see(admin, 'Compte jules réactivé');
  await signIn(again, 'jules', FIRST_PASSWORD);
  await follow(again, 'Mes secrets');
  await entry(again, link).getByText('Ouvert une fois').waitFor();
});
