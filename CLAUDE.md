# StashBin

Partage de secrets chiffrés de bout en bout. PHP + SQLite (ou MariaDB) côté serveur, WebCrypto côté navigateur. **Aucun framework, aucune dépendance Composer** — c'est un parti pris, pas un manque : n'en introduisez pas.

## Invariants de sécurité

Ce sont les promesses du produit. Une modification qui en casse une est un bug, quelle qu'en soit la justification.

- **Le serveur ne voit jamais le texte en clair, la clé, ni le mot de passe.** Il stocke un payload opaque et le restitue à l'identique. Aucun déchiffrement côté serveur, jamais.
- **La clé de déchiffrement vit dans le fragment `#` de l'URL**, qui n'est pas transmis au serveur. Ne la déplacez pas dans la partie interrogeable, ni dans un cookie, ni dans un en-tête.
- **Créer exige un compte ; lire n'exige que le lien.** Supprimer exige une session ouverte **et**, soit le jeton remis au créateur, soit d'être le propriétaire du secret. Les deux titres sont distincts : l'un ne vaut jamais l'autre, et un inconnu connecté ne supprime rien qui ne soit à lui. Unique dérogation, et elle est explicite : `'auth' => false` dans `config.php` (ou `STASHBIN_AUTH=0`) ouvre création et suppression à tout visiteur. Le défaut livré est `true` et doit le rester ; tous les autres invariants tiennent quelle que soit la valeur.
- **Le jeton de suppression est stocké haché** (SHA-256), jamais en clair. Il voyage dans le fragment `#` du lien (`delete.php?id=…#jeton`) et n'atteint le serveur que par le `POST` du bouton : **aucun `GET` ne supprime quoi que ce soit**, un robot d'aperçu en envoie. Les anciens liens `api.php?id=…&delete=…` redirigent vers cette page.
- **Un secret à usage unique se revendique, il ne se vérifie pas.** `claim_burned()` écrit sous condition et lit le nombre de lignes modifiées : c'est le seul point atomique d'une requête. Servir puis détruire laisse une fenêtre large d'une requête PHP entière — vingt lecteurs simultanés en ont tiré dix-sept copies. Ne remettez jamais un contrôle avant le service à la place de l'écriture conditionnelle.
- **Rien ne décrit le contenu d'un secret, pas même une étiquette.** L'inventaire ne connaît que l'identifiant, les dates, les accès, et deux drapeaux : usage unique et mot de passe. Le second (`pwd`) recopie ce que le payload dit déjà en clair, et **s'efface avec lui** : toute écriture qui vide `payload` remet `pwd` à zéro. Un titre en clair a été écrit puis retiré : il rendait la liste plus lisible au prix de la seule métadonnée parlante que le serveur aurait pu lire. N'en réintroduisez pas sans que ce soit un choix assumé et écrit.
- **L'inventaire est cloisonné par compte.** La propriété se vérifie dans la requête SQL, pas avant : un identifiant qui n'est pas à vous ne correspond simplement à rien.
- **Le moteur de stockage est interchangeable, la promesse ne l'est pas.** SQLite par défaut, MariaDB si on le configure ; dans les deux cas le serveur ne stocke qu'un payload opaque, les identifiants restent sensibles à la casse (collation binaire imposée à la création des tables — sous une collation qui ignore la casse, `aB3` et `Ab3` deviennent le même secret, donc un lecteur reçoit le chiffré d'un autre), et StashBin crée ses tables, jamais la base.
- **Le document root est `public/`.** Le reste du dépôt ne doit jamais être servi.
- **HTTPS est une condition de fonctionnement, pas un durcissement.** `crypto.subtle` n'existe que dans un contexte sécurisé (HTTPS ou origine loopback) : servi en HTTP simple sur un nom d'hôte ordinaire, StashBin ne peut rien chiffrer du tout.

## Commandes

```bash
./tests/run.sh                    # 328 tests, quelques minutes — à lancer avant de valider
./tests/run.sh --no-browser       # sans Chromium, plus rapide pendant l'itération
./tests/run.sh --db mariadb       # les mêmes suites contre MariaDB
./tests/run.sh --matrix           # suites PHP sur les huit combinaisons version × serveur

./containers/stashbin.sh up       # instance de développement (PHP 8.4 + Apache)
./containers/stashbin.sh up 8.6 nginx
AUTH=0 ./containers/stashbin.sh up  # instance ouverte, sans authentification
DB=mariadb ./containers/stashbin.sh up  # avec un serveur MariaDB à côté
./containers/stashbin.sh user add alice
./containers/stashbin.sh down
./containers/stashbin.sh clean    # tout retirer une fois terminé
```

`tests/run.sh` renvoie `0` si et seulement si tout passe. Lancez-le avant de proposer un commit ; s'il échoue, corrigez plutôt que d'ajuster le test, sauf si le test lui-même est faux (ça arrive, dites-le alors explicitement).

## Conventions

- **Tout ce qui est publié est en anglais** : commentaires du code, descriptions et messages d'assertion des tests, sorties des scripts, messages de commit, titres et corps de pull request, noms de branche, et tous les `.md` — à l'exception de `README.fr.md` et de ce fichier. Les identifiants du code (fonctions, variables, colonnes) l'étaient déjà. **Ce fichier et nos échanges restent en français.**
- L'historique d'avant l'internationalisation est en français. On ne le réécrit pas : la rupture est datée et se lit très bien.
- **`README.md` est en anglais, `README.fr.md` en français, et l'anglais fait foi.** Toute modification de l'un vient avec sa traduction dans l'autre, dans le même commit — un test de `tests/unit.test.php` compare la structure des sections et le nombre de tests annoncé, et échoue si un seul des deux a bougé. Les autres `.md` restent monolingues : les dupliquer, c'est garantir qu'ils divergent.
- **Aucun texte d'interface en dur.** Toute chaîne vue par un visiteur passe par `t()` et vit dans `src/lang/`. `src/lang/fr.php` fait référence : une clé qui n'y figure pas n'a pas de repli. Ne le confondez pas avec `default_locale`, qui vaut `en` et désigne la langue *servie* quand la négociation ne trouve rien.
- Un commentaire explique une contrainte que le code ne peut pas montrer. Pas de commentaire qui paraphrase la ligne suivante, ni qui s'adresse au relecteur d'une pull request.
- `declare(strict_types=1);` en tête de tout fichier PHP contenant du code exécutable. `config.php`, qui ne fait que retourner un tableau, en est exempt.
- Requêtes préparées systématiques. `db()->quote()` est toléré dans les tests, jamais dans `public/` ni `src/`.
- Le CHANGELOG suit Keep a Changelog : rubriques `Added`, `Fixed`, `Security`.

## Pièges vérifiés

Chacun a coûté du temps une fois ; ils sont documentés pour ne pas le refaire.

- **En conteneur, la CLI doit s'exécuter en `www-data`.** Un compte créé par `root` rend la base inaccessible en écriture au serveur web — et la panne ne se manifeste qu'à la création d'un secret, pas à la connexion. Utilisez `./containers/stashbin.sh user`, qui s'en charge.
- **Apache exige `AllowOverride None`** sur un montage en lecture seule, sinon il cherche un `.htaccess`, échoue, et renvoie `403` sur *toutes* les pages.
- **nginx plafonne les corps de requête à 1 Mio par défaut**, alors que `config.php` autorise 2 Mio. Toute configuration nginx doit fixer `client_max_body_size` au-dessus de `max_size`, sinon les gros secrets sont rejetés par un `413` avant d'atteindre PHP.
- **PDO_SQLite renvoie des entiers natifs depuis PHP 8.1.** `api.php` compare `expires` à `time()` sans transtypage et en dépend.
- **Depuis PHP 8.4, le coût bcrypt par défaut passe de 10 à 12.** Les comptes existants restent valides, et `verify_credentials()` les re-hache à la première connexion réussie : un hash moins coûteux répond plus vite qu'un compte inconnu, ce qui révèle que le compte existe.
- **Rien ne compare jamais le message d'une erreur d'API**, seulement son champ `code`. Les messages sont traduits ; le code, lui, est le contrat. Deux endroits s'y sont laissé prendre : `showError()` dans `stashbin.js`, puis le parcours de fumée de `containers/stashbin.sh` — celui-là est resté cassé une PR entière, parce qu'il n'est pas joué par `tests/run.sh`. La CI (`.github/workflows/tests.yml`) le joue désormais.
- **La CSP interdit le script inline**, donc les chaînes destinées au JavaScript ne peuvent pas être injectées dans un `<script>`. Elles voyagent en attribut `data-i18n` de `<body>`, posé par `client_strings()`. N'assouplissez pas la CSP pour contourner ça.
- **Les contextes Chromium des tests fixent leur langue explicitement.** L'interface suit `Accept-Language` et la langue par défaut du navigateur varie d'une image à l'autre : sans `locale:` explicite, les libellés attendus deviennent imprévisibles. Un test de traduction ouvre en plus son propre contexte, sans session, sinon `login.php` redirige vers la page de création.
- **Les tests navigateur partagent l'espace réseau du conteneur applicatif** pour obtenir une origine `127.0.0.1`, donc un contexte sécurisé. Ne remplacez pas ce montage par un drapeau Chromium de contournement : il ne fonctionne pas de façon fiable.
- **`view.php` sonde `?meta` avant tout le reste.** Un lecteur qui arrive après la disparition du secret n'atteint donc jamais la requête du payload : c'est pourquoi le journal enregistre la sonde *quand le secret est mort*, et elle seule. La sonde sur un secret vivant, elle, n'est pas une lecture — la compter afficherait « consulté » pour un secret que personne n'a vu.
- **`created` est en secondes.** Deux secrets créés dans la même seconde ne s'ordonnent pas d'eux-mêmes : l'inventaire trie `created DESC, rowid DESC`. Sans le second critère, l'ordre est indéterminé et un test navigateur le voit passer une fois sur deux.
- **La validation HTML5 native empêche l'événement `submit` d'être émis.** Le champ de date porte un `min` : Chromium refuse le formulaire lui-même, le gestionnaire `submit` n'est jamais appelé, et un test qui attend le message de l'application patiente jusqu'au délai d'attente. Le filet applicatif reste indispensable — un navigateur qui ne connaît pas `type="date"` le rend en champ texte et ne valide rien — et pour l'éprouver, un test pose `form.noValidate = true`.
- **Trois pages sur six fonctionnent sans JavaScript, trois ne le peuvent pas.** `login.php`, `logout.php` et `secrets.php` sont du HTML et des POST classiques : gardez-les ainsi. `index.php` et `view.php` chiffrent ou déchiffrent, `delete.php` lit son jeton dans le fragment, donc elles portent un `<noscript>` qui le dit. « Chargement… » est écrit par le script, jamais par le HTML — sinon la page promet sans script ce qu'elle ne tiendra pas.
- **Les instants sont écrits en UTC et localisés par le navigateur.** `time_tag()` pose l'instant trois fois dans un même élément — `datetime` pour la machine, `data-stamp` pour le script, et le texte UTC pour qui n'exécute aucun script — et `stashbin.js` réécrit ce texte. Ne remplacez pas ça par une conversion côté serveur : il ne connaît pas le fuseau du lecteur. C'est aussi pourquoi `secrets.php` charge le script.
- **PDO lie les paramètres en texte, et SQLite compare par classe de stockage : un entier est *toujours* inférieur à une chaîne.** `COUNT(*) < ?` avec `100` lié en texte est donc vrai quel que soit le compte — le plafond du journal n'a rien plafonné jusqu'à ce qu'on écrive `CAST(? AS INTEGER)`. Les comparaisons sur une colonne (`expires < ?`) y échappent : l'affinité `INTEGER` de la colonne convertit le paramètre. Le piège n'existe que lorsque les deux côtés sont des expressions.
- **Une requête laissée ouverte retient une transaction de lecture WAL.** `$stmt->fetch()` sans `closeCursor()`, puis une écriture sur la même connexion : « database is locked », et `busy_timeout` ne réessaie pas ce refus-là — c'est un conflit d'instantané, pas une attente de verrou. `api.php` ferme le curseur juste après la lecture, et toutes les écritures qui suivent en dépendent.
- **Une exception non rattrapée sortait en trace d'appel sous un statut `200`.** Un plantage passait donc pour un succès, ce qui a masqué la course ci-dessus pendant tout un test. `set_exception_handler()` dans `bootstrap.php` renvoie un `500` et le code stable `internal_error` ; ne le retirez pas au prétexte que `display_errors` est déjà à `Off` en production.
- **`json_extract()` lève une erreur sur une chaîne vide, pas un `NULL`.** Le payload d'une pierre tombale est effacé (`''`), donc toute lecture JSON de `payload` doit passer par `CASE WHEN json_valid(payload) THEN …`. Sans ce garde-fou, la migration qui remplit `pwd` échoue dès qu'une entrée est terminée — et une base neuve n'en a aucune, donc ça se voit tard.
- **SQLite traverse le payload pour atteindre les colonnes stockées derrière lui.** Lire `expires` ou `burn` d'une ligne dont le chiffré fait 200 Kio, c'est lire 200 Kio. Toute requête qui parcourt `pastes` doit donc être servie par un index couvrant (`pastes_by_owner` pour l'inventaire) ; ajouter une colonne à la liste, c'est l'ajouter à cet index.
- **L'expiration choisie se saisit en deux champs, `date` et `time`.** Un `datetime-local` unique donne un calendrier à Firefox et rien pour l'heure, qu'il faut taper. Les deux champs partent d'aujourd'hui à la minute suivante, et `syncExpiry()` les rafraîchit dès que l'instant qu'ils portent est passé : c'est ce qui évite qu'un formulaire laissé ouvert propose un moment révolu.
- **L'opcache du conteneur revalide toutes les 2 secondes.** Une mutation suivie immédiatement de son test rejoue l'ancien code : l'effet apparaît au tour suivant, et une mutation bien détectée passe pour ignorée — pendant que la précédente fait échouer un test sans rapport. Laissez passer quelques secondes entre l'écriture et l'exécution.
- **Le schéma n'est migré que si `schema_ready()` ne le reconnaît pas.** La question porte sur ce que la migration ajoute **en dernier** (`login_attempts`, et la colonne `pwd`). Un ajout au schéma se place avant, et la question doit être étendue pour le nommer : sinon les bases existantes ne le reçoivent jamais, alors que tous les tests sur base neuve passent.
- **Le SQL portable s'écrit en trois morceaux, pas en deux dialectes.** Ce que les moteurs épellent différemment vient de `src/db/<pilote>.php` par `sql()` : `json_bool` (lire un booléen JSON), `integer` (forcer une comparaison numérique), `sequence` (l'ordre d'insertion — `rowid` chez SQLite, une colonne `seq` chez MariaDB, qui n'a pas d'équivalent gratuit). Ces fragments sont interpolés dans la requête : rien qui vienne d'une requête HTTP n'a le droit d'y entrer.
- **`reads` est un mot réservé de MariaDB et de MySQL.** `COUNT(r.id) AS reads` marchait sous SQLite et sortait une erreur de syntaxe ailleurs ; l'alias est `read_count`. Une requête ne vaut pas qu'on se mette à échapper les identifiants.
- **Le niveau d'isolement par défaut d'InnoDB fait poser des verrous d'intervalle sur ce qu'une lecture parcourt.** Le journal des accès s'écrit par un `INSERT … SELECT` qui compte les lignes qu'il s'apprête à ajouter : deux lecteurs simultanés tiennent chacun un verrou partagé sur le même intervalle et veulent chacun y insérer — interblocage, signalé à l'un d'eux comme un échec de lecture de l'auto-incrément (erreur 1467, qui ne dit rien de sa cause). Le pilote MySQL demande `READ COMMITTED`, qui est aussi le comportement de SQLite en WAL. Ne le retirez pas : le test des vingt lecteurs simultanés le rattrape, mais après une demi-heure de recherche.
- **PDO cite les paramètres quand c'est lui qui prépare la requête.** Un `LIMIT ?` cité est une erreur de syntaxe côté MySQL : le pilote coupe `ATTR_EMULATE_PREPARES`, et `secrets.php` lie de toute façon son plafond en `PARAM_INT`. La même option rend les entiers natifs au retour, ce dont `api.php` dépend pour comparer `expires` à `time()`.
- **`JSON_EXTRACT()` de MySQL rend du JSON, pas une valeur SQL.** Un booléen revient en texte `true`, là où SQLite rend `1` — et le drapeau `pwd` du payload a été écrit tantôt en booléen, tantôt en entier. Le fragment `json_bool` du pilote MySQL accepte les deux.
- **La base MariaDB doit exister avant le démarrage ; les tables, non.** StashBin les crée, mais créer une base demande un privilège qu'une application n'a pas à détenir. `tests/run.sh --db mariadb` recrée la base vide entre chaque suite, exactement comme il efface le volume SQLite.
- **Ne restaurez jamais un fichier par `git checkout` pendant une mutation de test** tant que le travail n'est pas commité : les fichiers nouveaux ne sont pas connus de git, et les fichiers modifiés reviennent à `HEAD`, pas à l'état d'avant la mutation. Commitez d'abord, mutez ensuite.

## Organisation

```
config.php          valeurs littérales : authentification, expirations, taille
                    max, base de données, langue de repli ; surcharges
                    d'environnement dans env_overrides() de src/bootstrap.php
public/             document root — pages, api.php, assets/
  secrets.php         inventaire du créateur : états, journal des accès
  assets/stashbin.js  toute la cryptographie navigateur
src/bootstrap.php   base, sessions, CSRF, langue, helpers ; tout le code partagé
src/db/             un fichier par moteur offert ; sqlite.php documente le contrat
src/lang/           un fichier par langue offerte ; fr.php fait référence
bin/user.php        gestion des comptes en CLI
bin/purge.php       efface ce qui a expiré, pour cron
containers/         banc d'essai PHP 8.3→8.6 × Apache/nginx
tests/              jeu de test — voir tests/README.md
data/               base SQLite (ignorée par git)
```

Deux répertoires font exception à la règle du fichier unique, et pour la même raison : `src/lang/` et `src/db/` n'ajoutent pas du code partagé, ils déclinent un contrat que `src/bootstrap.php` connaît seul. Ajouter une langue ou un moteur, c'est y déposer un fichier, sans toucher au code.

`src/bootstrap.php` est volontairement le seul fichier partagé : pas d'autoloader, pas de hiérarchie de classes. Ajoutez-y une fonction plutôt que de créer un fichier pour trois lignes.

## Écrire des tests

Toute modification du comportement doit venir avec un test. Le socle est `tests/lib.php` — assertions et client HTTP en une centaine de lignes, sans PHPUnit ni Composer.

- Une règle métier ou un cas d'erreur → `tests/api.test.php`
- Une garantie de sécurité, ou le cloisonnement d'un inventaire → `tests/security.test.php`
- Un comportement propre à l'instance ouverte → `tests/noauth.test.php`, jouée contre un second conteneur démarré avec `STASHBIN_AUTH=0` (le réglage est lu au démarrage, il n'y a pas de bascule à chaud)
- Une fonction de `src/bootstrap.php` → `tests/unit.test.php`
- Une traduction ou la négociation de langue → `tests/unit.test.php` pour les fonctions, `tests/browser.test.mjs` pour ce que voit le visiteur

Les suites affirment parfois des libellés d'interface **en français** : `tests/lib.php` pose `Accept-Language: fr` sur chaque requête et le contexte Chromium fixe `locale: 'fr-FR'`, pour que ces libellés ne dépendent pas du repli du serveur. `new Http($base, language: null)` sert à éprouver le repli lui-même.
- De la cryptographie ou un parcours d'interface → `tests/browser.test.mjs`

Les suites qui passent par HTTP lisent la base réelle de l'instance : leur SQL doit donc être compris par les deux moteurs (`INSERT OR REPLACE` et `PRAGMA` n'en font pas partie ; `table_columns()` de `tests/lib.php` remplace le second). `unit.test.php` fait exception et garde son fichier SQLite : il inspecte le schéma par `PRAGMA`, et neutralise pour cela les variables `STASHBIN_DB_*` de l'instance. Ce qui ne dépend d'aucun moteur — la forme du réglage `db`, le chargement d'un pilote, les fragments SQL — s'y teste sans base du tout.

Toute modification touchant au stockage se valide sur les deux moteurs : `./tests/run.sh` puis `./tests/run.sh --db mariadb`.

Les suites PHP tournent **dans le conteneur applicatif** : elles peuvent donc confronter la réponse HTTP au contenu réel de la base, ce qui est le seul moyen de vérifier qu'un jeton est bien stocké haché ou qu'un payload n'est jamais déchiffré.

Le libellé d'un test se lit comme une phrase et décrit le comportement attendu, pas la mécanique : « un visiteur anonyme ne peut pas créer de secret (401) », pas « test création 401 ».

Après avoir ajouté une fonctionnalité, cassez-la volontairement et vérifiez qu'au moins un test s'en aperçoit. Le jeu de test actuel a été validé ainsi : soixante-cinq régressions introduites, soixante-cinq détectées.

## Git

- Ne committez pas sur `main` : créez une branche, puis proposez une pull request.
- Ne committez et ne poussez que si on vous le demande.
- Messages de commit, titres et corps de pull request en anglais, à l'impératif ou au substantif, avec un corps qui explique le *pourquoi* quand il n'est pas évident.
