# StashBin

Partage de secrets chiffrés de bout en bout. PHP + SQLite (ou MariaDB, MySQL, PostgreSQL) côté serveur, WebCrypto côté navigateur. **Aucun framework, aucune dépendance Composer** — c'est un parti pris, pas un manque : n'en introduisez pas.

## Invariants de sécurité

Ce sont les promesses du produit. Une modification qui en casse une est un bug, quelle qu'en soit la justification. En voici l'essentiel ; **le détail, le pourquoi et les pièges déjà rencontrés sont dans [`CONTRIBUTING.md`](CONTRIBUTING.md), en anglais. Lisez la section du domaine avant d'y toucher**, et tenez les deux à jour ensemble.

- **Le serveur ne voit jamais le texte, la clé, ni le mot de passe.** La clé vit dans le fragment `#`. Seule dérogation : `server_encryption`, éteint par défaut, fermé à nos pages.
- **Rien ne décrit le contenu d'un secret**, pas même une étiquette, ni la présence d'un fichier. Toute écriture qui vide `payload` remet `pwd` à zéro.
- **Un fichier joint n'est jamais un upload** : il voyage dans le payload, et tout se vérifie à la lecture.
- **Créer exige un compte ; lire n'exige que le lien.** Supprimer exige une session **et**, soit le jeton, soit la propriété. `'auth' => false` est la seule dérogation.
- **Aucun `GET` ne supprime quoi que ce soit.** Les jetons (suppression, invitation, API, « rester connecté ») sont hachés en base, montrés une fois, et voyagent dans le `#`.
- **Un secret à usage unique se revendique, il ne se vérifie pas** (`claim_burned()`, `claim_read()`) : une écriture conditionnelle, jamais un contrôle avant le service.
- **Une réponse perdue se redemande** pendant dix minutes, par la même page (`src/reading.php`). Un secret terminé peut donc avoir encore son payload : tout ce qui supprime, expire ou purge doit l'effacer.
- **Sans le lien entier, on ne lit ni ne détruit rien** : `opens_link()` tranche **avant** `claim_burned()`.
- **Une règle de l'administrateur ne porte que sur ce que le serveur constate lui-même**, et s'impose à toute création (`src/rules.php`).
- **Un administrateur gère des comptes, pas des secrets**, et ne change aucun réglage depuis l'interface. L'inventaire est cloisonné dans la requête SQL.
- **Désactiver un compte ferme ses sessions pour de bon** (`session_epoch`) ; toute modification passe par `change_account()`.
- **L'API est fermée par défaut, et ne crée que des secrets.** Un champ inconnu est refusé. L'ordre des contrôles fait la sécurité (`src/creation.php`).
- **« Je ne sais pas » n'est jamais une réponse de l'annuaire ni du fournisseur** : ni laisser entrer, ni tout fermer. Une réponse ne dit jamais qui existe.
- **Ce qui détruit sur la foi d'une date passe par `clock_trusted()`** ; ce qui écrit un secret, par `enough_room()`.
- **Le document root est `public/`**, et HTTPS une condition de fonctionnement.
- **Une nouvelle fonction des pages se propage à l'API, aux trois clients et à leur documentation dans la même PR.**

## Commandes

```bash
./tests/run.sh                    # tout, quelques minutes — à lancer avant de valider
./tests/run.sh --only api/reading  # une suite, ou un de ses fichiers (à répéter pour plusieurs)
./tests/run.sh --no-browser       # sans Chromium, plus rapide pendant l'itération
./tests/run.sh --browser firefox  # les tests navigateur seuls, sur Firefox (ou webkit, le moteur de Safari)
./tests/run.sh --version 8.3       # la plus ancienne version prise en charge
./tests/run.sh --db mariadb       # les mêmes suites contre MariaDB (ou mysql, postgresql)
./tests/run.sh --matrix           # suites PHP sur les huit combinaisons version × serveur

./containers/stashbin.sh up       # instance de développement (PHP 8.4 + Apache)
./containers/stashbin.sh up 8.6 nginx
AUTH=0 ./containers/stashbin.sh up  # instance ouverte, sans authentification
DB=mariadb ./containers/stashbin.sh up  # avec un serveur MariaDB à côté (ou postgresql)
./containers/stashbin.sh user add alice
./containers/stashbin.sh down
./containers/stashbin.sh clean    # tout retirer une fois terminé
```

`tests/run.sh` renvoie `0` si et seulement si tout passe. Lancez-le avant de proposer un commit ; s'il échoue, corrigez plutôt que d'ajuster le test, sauf si le test lui-même est faux (ça arrive, dites-le alors explicitement).

## Conventions

- **Tout ce qui est publié est en anglais** : commentaires du code, descriptions et messages d'assertion des tests, sorties des scripts, messages de commit, titres et corps de pull request, noms de branche, et tous les `.md` — à l'exception des `.fr.md` et de ce fichier. Les identifiants du code (fonctions, variables, colonnes) l'étaient déjà. **Ce fichier et nos échanges restent en français.**
- L'historique d'avant l'internationalisation est en français. On ne le réécrit pas : la rupture est datée et se lit très bien.
- **Le README présente et oriente ; le détail va dans `docs/`** : `ADMINISTRATION` pour qui s'occupe d'une instance, `API` pour qui écrit un script, `STRUCTURE` pour qui lit le code. L'installation reste dans `DEPLOYMENT.md`. Une chose ne s'écrit qu'à un endroit, les autres y renvoient.
- **Le README, `DEPLOYMENT` et `docs/` existent en anglais (`X.md`) et en français (`X.fr.md`), et l'anglais fait foi.** Toute modification de l'un vient avec sa traduction dans l'autre, dans le même commit — `tests/unit/documentation.php` compare la structure des sections et les commandes, et suit chaque lien entre documents. Les autres `.md` restent monolingues : les dupliquer, c'est garantir qu'ils divergent.
- **Aucun texte d'interface en dur.** Toute chaîne vue par un visiteur passe par `t()` et vit dans `src/lang/`. `src/lang/fr.php` fait référence : une clé qui n'y figure pas n'a pas de repli. Ne le confondez pas avec `default_locale`, qui vaut `en` et désigne la langue *servie* quand la négociation ne trouve rien.
- Un commentaire explique une contrainte que le code ne peut pas montrer. Pas de commentaire qui paraphrase la ligne suivante, ni qui s'adresse au relecteur d'une pull request.
- `declare(strict_types=1);` en tête de tout fichier PHP contenant du code exécutable. `config.php`, qui ne fait que retourner un tableau, en est exempt.
- Requêtes préparées systématiques. `db()->quote()` est toléré dans les tests, jamais dans `public/` ni `src/`.
- Le CHANGELOG suit Keep a Changelog : rubriques `Changed`, `Added`, `Fixed`, `Security`. Dater une version, c'est aussi changer `STASHBIN_VERSION` (`src/html.php`) : un test compare les deux.

## Organisation

Le plan du dépôt, fichier par fichier, est dans [`docs/STRUCTURE.fr.md`](docs/STRUCTURE.fr.md). Une fonction va dans le fichier de son domaine, jamais dans `bootstrap.php`. Pas d'autoloader, pas de hiérarchie de classes : des fonctions, et un fichier par sujet.

- **Une page ne contient ni SQL ni règle métier.** Elle lit la requête, appelle `src/`, affiche. Le squelette HTML vient de `page_start()` et `page_end()`.
- **Un fichier qui dépasse 300 lignes environ se découpe**, par sujet et non par taille. N'ouvrez pas pour autant un fichier pour trois lignes.
- **Un nouveau domaine s'ajoute à la liste de `bootstrap.php`.** Rien ne s'y exécute au chargement.
- **Un ajout au schéma** se place avant ce que `schema_ready()` demande, et s'ajoute à sa question, sinon les bases existantes ne le reçoivent jamais.
- **L'interface tient en quelques pièces, réutilisez-les** : `topbar()`, `.card`, `.stack`, `.list`, `.row`, `<details>`. Un seul bouton plein par page ; les autres sont `.quiet`, et `.danger` pour ce qui détruit. Couleurs dans `style.css` et `dark.css`, modifiés ensemble. Pas d'emoji. Une action irréversible ne part jamais d'un seul appui (`confirm_dialog()`).
- **Le JavaScript est en modules ES**, sans compilation. `crypto.js` n'importe rien et ne touche pas au DOM.
- **Un module JavaScript que le navigateur a gardé** peut tourner avec une page d'aujourd'hui : un changement incompatible prend un nouveau nom de fichier.
- `src/lang/` et `src/db/` déclinent un contrat : ajouter une langue ou un moteur, c'est y déposer un fichier.

## Écrire des tests

Toute modification du comportement doit venir avec un test. Chaque suite (`tests/api.test.php`…) ne fait que préparer le terrain et charger les fichiers du répertoire du même nom : c'est là que s'écrivent les tests, et un nouveau fichier s'ajoute à sa liste. Le socle est `tests/lib.php` — assertions et client HTTP sans PHPUnit ni Composer.

- Une règle métier ou un cas d'erreur → `tests/api.test.php`
- Une garantie de sécurité, ou le cloisonnement d'un inventaire → `tests/security.test.php`
- Un comportement propre à l'instance ouverte → `tests/noauth.test.php`, jouée contre un second conteneur démarré avec `STASHBIN_AUTH=0` (le réglage est lu au démarrage, il n'y a pas de bascule à chaud)
- La connexion par l'annuaire → `tests/directory.test.php`, jouée contre OpenLDAP puis Samba (Active Directory)
- La connexion unique → `tests/sso.test.php`, jouée contre Keycloak
- Une fonction de `src/` → `tests/unit/`, dans le fichier du même domaine
- Une traduction ou la négociation de langue → `tests/unit.test.php` pour les fonctions, `tests/browser.test.mjs` pour ce que voit le visiteur

Les suites affirment parfois des libellés d'interface **en français** : `tests/lib.php` pose `Accept-Language: fr` sur chaque requête et le contexte Chromium fixe `locale: 'fr-FR'`, pour que ces libellés ne dépendent pas du repli du serveur. `new Http($base, language: null)` sert à éprouver le repli lui-même.
- Un client sans PHP → `tests/browser/clients.mjs` ; ce que Windows seul peut dire, `tests/clients/session.ps1`, joué par la CI
- De la cryptographie ou un parcours d'interface → `tests/browser.test.mjs`
- Une histoire à plusieurs personnes, du début à la fin → `tests/browser/scenarios.mjs`, qui ne se sert que de ce qui est écrit à l'écran (libellés, boutons, messages), jamais d'un `id`

Les suites qui passent par HTTP lisent la base réelle de l'instance : leur SQL doit donc être compris par tous les moteurs (`INSERT OR REPLACE` et `PRAGMA` n'en font pas partie ; `table_columns()` de `tests/lib.php` remplace le second). `unit.test.php` fait exception et garde son fichier SQLite : il inspecte le schéma par `PRAGMA`, et neutralise pour cela les variables `STASHBIN_DB_*` de l'instance. Ce qui ne dépend d'aucun moteur — la forme du réglage `db`, le chargement d'un pilote, les fragments SQL — s'y teste sans base du tout.

Toute modification touchant au stockage se valide sur chaque moteur : `./tests/run.sh`, puis `--db mariadb`, `--db mysql` et `--db postgresql`.

Les suites PHP tournent **dans le conteneur applicatif** : elles peuvent donc confronter la réponse HTTP au contenu réel de la base, ce qui est le seul moyen de vérifier qu'un jeton est bien stocké haché ou qu'un payload n'est jamais déchiffré.

Le libellé d'un test se lit comme une phrase et décrit le comportement attendu, pas la mécanique : « un visiteur anonyme ne peut pas créer de secret (401) », pas « test création 401 ».

Après avoir ajouté une fonctionnalité, cassez-la volontairement et vérifiez qu'au moins un test s'en aperçoit.

Pendant une mutation, commitez d'abord : `git checkout` ramène à `HEAD`, pas à l'instant d'avant. Et attendez quelques secondes entre l'écriture et l'exécution, l'opcache ne regarde les fichiers que toutes les 2 secondes.

## Git

- Ne committez pas sur `main` : créez une branche, puis proposez une pull request. GitHub protège `main` : ni poussée forcée ni suppression, et une fusion attend les 14 jobs de `tests.yml`. En renommer un oblige à changer cette règle, sinon plus rien ne fusionne.
- Ne committez et ne poussez que si on vous le demande.
- Messages de commit, titres et corps de pull request en anglais, à l'impératif ou au substantif, avec un corps qui explique le *pourquoi* quand il n'est pas évident.
