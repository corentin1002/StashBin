# StashBin

Partage de secrets chiffrés de bout en bout. PHP + SQLite (ou MariaDB, MySQL, PostgreSQL) côté serveur, WebCrypto côté navigateur. **Aucun framework, aucune dépendance Composer** — c'est un parti pris, pas un manque : n'en introduisez pas.

## Invariants de sécurité

Ce sont les promesses du produit. Une modification qui en casse une est un bug, quelle qu'en soit la justification.

- **Le serveur ne voit jamais le texte en clair, la clé, ni le mot de passe.** Il stocke un payload opaque et le restitue à l'identique. Aucun déchiffrement côté serveur, jamais.
- **La clé de déchiffrement vit dans le fragment `#` de l'URL**, qui n'est pas transmis au serveur. Ne la déplacez pas dans la partie interrogeable, ni dans un cookie, ni dans un en-tête.
- **Créer exige un compte ; lire n'exige que le lien.** Supprimer exige une session ouverte **et**, soit le jeton remis au créateur, soit d'être le propriétaire du secret. Les deux titres sont distincts : l'un ne vaut jamais l'autre, et un inconnu connecté ne supprime rien qui ne soit à lui. Unique dérogation, et elle est explicite : `'auth' => false` dans `config.php` (ou `STASHBIN_AUTH=0`) ouvre création et suppression à tout visiteur. Le défaut livré est `true` et doit le rester ; tous les autres invariants tiennent quelle que soit la valeur.
- **Le jeton de suppression est stocké haché** (SHA-256), jamais en clair. Il voyage dans le fragment `#` du lien (`delete.php?id=…#jeton`) et n'atteint le serveur que par le `POST` du bouton : **aucun `GET` ne supprime quoi que ce soit**, un robot d'aperçu en envoie. Les anciens liens `api.php?id=…&delete=…` redirigent vers cette page.
- **Un secret à usage unique se revendique, il ne se vérifie pas.** `claim_burned()` écrit sous condition et lit le nombre de lignes modifiées : c'est le seul point atomique d'une requête. Servir puis détruire laisse une fenêtre large d'une requête PHP entière — vingt lecteurs simultanés en ont tiré dix-sept copies. Ne remettez jamais un contrôle avant le service à la place de l'écriture conditionnelle. Un nombre de lectures se décompte pareil (`claim_read()`, colonne `reads_left`) et la dernière passe par `claim_burned()` ; une seule lecture reste `burn = 1`, avec `reads_left` à `NULL`. `burn` dans une réponse veut dire « cette lecture détruit », dernière lecture comprise.
- **Rien ne décrit le contenu d'un secret, pas même une étiquette.** L'inventaire ne connaît que l'identifiant, les dates, les accès, les lectures restantes, et deux drapeaux : usage unique et mot de passe. Le dernier (`pwd`) recopie ce que le payload dit déjà en clair, et **s'efface avec lui** : toute écriture qui vide `payload` remet `pwd` à zéro. Un titre en clair a été écrit puis retiré : il rendait la liste plus lisible au prix de la seule métadonnée parlante que le serveur aurait pu lire. N'en réintroduisez pas sans que ce soit un choix assumé et écrit.
- **Les fichiers joints sont du chiffré comme le reste, et un danger pour qui les ouvre.** Aucun upload : ils voyagent dans le payload, donc rien ne s'écrit sur le disque et `$_FILES` ne sert nulle part. Toutes nos pages écrivent le même format (`"v": 3`, `content.js`), avec ou sans fichier, pour que le serveur ne sache pas s'il y en a. Qui a un compte peut fabriquer un payload à la main : c'est donc à la lecture que tout se vérifie, le nom d'abord (`safeName()`). Un fichier se remet en téléchargement, en `application/octet-stream`, jamais affiché ni ouvert, même une image.
- **L'inventaire est cloisonné par compte.** La propriété se vérifie dans la requête SQL, pas avant : un identifiant qui n'est pas à vous ne correspond simplement à rien.
- **Un administrateur gère des comptes, pas des secrets.** Il voit des totaux par compte ; jamais un identifiant, une date de secret ou un lecteur. Il ne peut modifier aucun réglage depuis l'interface (`admin.php` les affiche, nommés un par un, sans jamais les identifiants de la base). Personne n'agit sur son propre compte depuis `users.php` : c'est ce qui garantit qu'il reste un administrateur, à condition que `manage_account()` garde son écriture verrouillante avant la vérification. L'instance ouverte n'a pas d'administration du tout.
- **Un jeton d'invitation se traite comme un jeton de suppression** : haché en base, dans le fragment `#`, consommé par une écriture conditionnelle, montré une seule fois. L'envoi par email (`mail_from`, vide par défaut) part de la page qui montre le lien, seule à connaître le jeton ; l'adresse du destinataire ne s'enregistre nulle part. Il porte son émetteur (`invite_by`), qui doit encore être administrateur quand le lien sert (`still_administrator()`) : l'entreprise ne nous prévient pas d'un départ, on le lui demande. De plus, rétrograder, désactiver ou supprimer un administrateur annule les liens qu'il a émis, sinon il reviendrait par l'un d'eux. Un lien ne s'émet depuis l'interface que par `invite_account()`, qui vérifie les droits sous verrou.
- **Désactiver un compte ferme ses sessions pour de bon.** `session_epoch` entre dans l'empreinte de session et augmente à chaque désactivation : réactiver ne ranime rien. Toute modification d'un compte passe par `change_account()`, partagée par l'interface et `bin/user.php`.
- **« Rester connecté » est un jeton comme les autres** : haché en base (`remembered_logins`), non coché par défaut, 30 jours. Il porte l'empreinte de session, donc tout ce qui ferme les sessions d'un compte le ferme aussi ; se déconnecter l'efface côté serveur, pas seulement dans le navigateur. La reprise se fait dans `start_session()`, et le jeton CSRF en dérive : une page restée ouverte plus longtemps que sa session peut encore envoyer son secret.
- **Le moteur de stockage est interchangeable, la promesse ne l'est pas.** SQLite par défaut, MariaDB, MySQL ou PostgreSQL si on le configure ; dans tous les cas le serveur ne stocke qu'un payload opaque, les identifiants restent sensibles à la casse (collation binaire imposée à la création des tables — sous une collation qui ignore la casse, `aB3` et `Ab3` deviennent le même secret, donc un lecteur reçoit le chiffré d'un autre), et StashBin crée ses tables, jamais la base.
- **Le document root est `public/`.** Le reste du dépôt ne doit jamais être servi.
- **L'application installée n'a pas de service worker, et n'est pas une cible de partage.** Le premier serait un endroit où garder un secret ; la seconde enverrait le texte en clair au serveur. `manifest.php` suffit à l'installation.
- **L'API est fermée par défaut** : `'api' => false` (défaut livré, et qui doit le rester ; `STASHBIN_API`) refuse tout programme par `api_closed`, avant même de regarder qui il est, sinon elle resterait un endroit où essayer des mots de passe. Nos pages passent par le même `api.php` et n'en dépendent pas. Un réglage absent vaut fermé. Les suites tournent API ouverte (`tests/run.sh`) ; ce qui concerne l'API fermée s'éprouve avec `with_instance()`.
- **L'API ne crée que des secrets, et ne reçoit de texte en clair que si on l'y autorise.** Dérogation explicite et assumée au premier invariant : `'server_encryption' => true` (défaut livré `false`, et qui doit le rester) laisse un programme envoyer `secret`, que le serveur chiffre par `encrypt_secret()` puis oublie. Ni le texte ni la clé ne s'écrivent nulle part, pas même dans un fichier temporaire : d'où le plafond de 8 Kio, sous le seuil où PHP déverse un corps de requête sur le disque. Le chemin est fermé aux sessions : nos pages chiffrent toujours elles-mêmes. Un programme s'identifie en HTTP Basic par `sign_in()`, le même chemin et le même compte d'échecs que le formulaire. Il se reconnaît à l'absence de `X-CSRF-Token`, et doit annoncer du JSON : c'est ce qui remplace le jeton CSRF, un navigateur n'en envoyant pas à un autre site sans le lui demander. Le format de `encrypt_secret()` et celui de `crypto.js` sont tenus ensemble par `tests/vector.json` ; celui des trois clients (`clients/stash.php`, `stash.py`, `stash.ps1`) et de `content.js` par `tests/vector-files.json`, et le QR code qu'ils affichent dans un terminal par `tests/vector-qr.json`. Les clients écrivent `"v": 3` même sans fichier, sinon le numéro de format dirait au serveur quels secrets en ont un. **Un champ que l'API ne connaît pas est refusé en étant nommé** (`CREATION_FIELDS`), jamais ignoré : `max_read` pour `max_reads` créait un secret lisible sans limite. **Renvoyer une création ne crée rien de plus** (`idempotency_key`, `create_once()`) : l'identifiant et le jeton de suppression se déduisent de la clé par un hachage, donc rien ne s'enregistre et personne ne choisit un identifiant, ce qui permettrait de mettre un autre secret derrière un lien déjà donné. C'est l'insertion qui tranche, pas une vérification avant elle. La clé vaut le jeton de suppression : ni journal, ni base. Elle est refusée avec `secret`, chiffré à neuf à chaque fois. **Les règles de l'administrateur s'imposent à toute création** (`src/rules.php` : `max_lifetime`, `max_reads`), page ou programme, et c'est `api.php` qui tranche, le formulaire ne fait que les montrer. Ce qui en sort est refusé, jamais ramené dans la limite ; une règle incompréhensible arrête la création au lieu d'être ignorée. **Une règle ne porte que sur ce que le serveur constate lui-même** : un mot de passe obligatoire, ou sa longueur, se croirait sur parole, et une règle qu'on contourne n'en est pas une. **Une nouvelle fonction des pages se propage à l'API, aux trois clients et à leur documentation dans la même PR.**
- **Un token d'API ne crée que des secrets.** Il s'envoie en `Authorization: Bearer`, ne vaut rien ailleurs que sur le `POST` de `api.php`, et ne se montre qu'une fois ; seul son haché est en base (`api_tokens`). Chacun gère les siens dans `tokens.php`, un administrateur ne les voit pas. Désactiver un compte les supprime pour de bon ; changer de mot de passe, non, et la page le dit. Ses échecs ne comptent pas comme des connexions ratées : il ne se devine pas.
- **L'annuaire dit qui entre, jamais ce qui est écrit** (`src/ldap.php` l'interroge, `src/directory.php` en tire des comptes ; `users.source` et `external_id`). Le mot de passe ne s'enregistre pas et ne part que sur une connexion chiffrée au certificat vérifié : aucun réglage ne l'assouplit. Un compte local garde son nom : l'annuaire n'est jamais interrogé à son sujet. Toute session et tout token passent par `still_welcome()`, qui ferme l'accès de qui est parti. « Je ne sais pas » (`DirectoryUnavailable`) n'est jamais une réponse : ni entrer, ni tout fermer. Les échecs se comptent par personne et sous le seuil de l'annuaire, sinon un inconnu verrouille des comptes Windows.
- **Le fournisseur OpenID Connect est cru sur sa connexion, pas sur sa signature** (`src/oidc.php` lui parle, `src/sso.php` fait l'aller-retour). Le jeton d'identité n'est accepté que parce qu'il vient de lui, en HTTPS au certificat vérifié : un jeton arrivé par le navigateur ne doit jamais passer par `sso_claims()`. `state`, `nonce` et PKCE lient la réponse à ce navigateur et à cet essai, qui ne sert qu'une fois. On reconnaît quelqu'un par `iss` et `sub`, jamais par son nom ni son email : un homonyme reçoit un autre compte. Le jeton de renouvellement est chiffré avec le `client_secret` (`sso_grants`) et une seule requête à la fois s'en sert. « L'accès a pris fin » suspend (`suspend_access()`), « plus dans le groupe » ferme (`close_access()`), et une erreur qui parle de nous (`invalid_client`) ne ferme rien.
- **HTTPS est une condition de fonctionnement, pas un durcissement.** `crypto.subtle` n'existe que dans un contexte sécurisé (HTTPS ou origine loopback) : servi en HTTP simple sur un nom d'hôte ordinaire, StashBin ne peut rien chiffrer du tout. `require_https()` redirige le HTTP simple dès que l'instance a été vue en HTTPS (jalon `https`) : pas avant, sinon la page de santé, qui signale l'absence de HTTPS comme critique, deviendrait inaccessible.

## Commandes

```bash
./tests/run.sh                    # tout, quelques minutes — à lancer avant de valider
./tests/run.sh --only api/reading  # une suite, ou un de ses fichiers (à répéter pour plusieurs)
./tests/run.sh --no-browser       # sans Chromium, plus rapide pendant l'itération
./tests/run.sh --browser firefox  # les tests navigateur seuls, sur Firefox (ou webkit, le moteur de Safari)
./tests/run.sh --version 8.1       # la plus ancienne version prise en charge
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
- Le CHANGELOG suit Keep a Changelog : rubriques `Added`, `Fixed`, `Security`. Dater une version, c'est aussi changer `STASHBIN_VERSION` (`src/html.php`) : un test compare les deux.

## Pièges vérifiés

Chacun a coûté du temps une fois ; ils sont documentés pour ne pas le refaire.

- **En conteneur, la CLI doit s'exécuter en `www-data`.** Un compte créé par `root` rend la base inaccessible en écriture au serveur web — et la panne ne se manifeste qu'à la création d'un secret, pas à la connexion. Utilisez `./containers/stashbin.sh user`, qui s'en charge.
- **Apache exige `AllowOverride None`** sur un montage en lecture seule, sinon il cherche un `.htaccess`, échoue, et renvoie `403` sur *toutes* les pages.
- **nginx plafonne les corps de requête à 1 Mio par défaut**, alors que `config.php` autorise 14 Mio. Toute configuration nginx doit fixer `client_max_body_size` au-dessus de `max_size`, sinon les gros secrets sont rejetés par un `413` avant d'atteindre PHP. PHP a la sienne, `post_max_size` : `max_size()` rend la plus petite des deux, ne lisez jamais `config()['max_size']` directement.
- **PDO_SQLite renvoie des entiers natifs depuis PHP 8.1.** `api.php` compare `expires` à `time()` sans transtypage et en dépend.
- **Depuis PHP 8.4, le coût bcrypt par défaut passe de 10 à 12.** Les comptes existants restent valides, et `verify_credentials()` les re-hache à la première connexion réussie : un hash moins coûteux répond plus vite qu'un compte inconnu, ce qui révèle que le compte existe.
- **Une trace d'appel contient les arguments, donc les mots de passe.** Une base en panne pendant une connexion les écrivait dans le journal du serveur ; `zend.exception_ignore_args` est posé par `bootstrap.php`, parce que le défaut de PHP est de les garder.
- **Rien ne compare jamais le message d'une erreur d'API**, seulement son champ `code`. Les messages sont traduits ; le code, lui, est le contrat. Deux endroits s'y sont laissé prendre : `showError()` dans `assets/js/view.js`, puis le parcours de fumée de `containers/stashbin.sh` — celui-là est resté cassé une PR entière, parce qu'il n'est pas joué par `tests/run.sh`. La CI (`.github/workflows/tests.yml`) le joue désormais.
- **Pas de `curl … | grep -q` sous `pipefail`.** `grep -q` ferme le tube à la première correspondance, `curl` échoue alors à écrire la suite (statut 23), et un contrôle juste passe pour raté dès que la page arrive en deux morceaux. Le parcours de `containers/stashbin.sh` lit tout : `grep … >/dev/null`.
- **La CSP interdit le script inline**, donc les chaînes destinées au JavaScript ne peuvent pas être injectées dans un `<script>`. Elles voyagent en attribut `data-i18n` de `<body>`, posé par `client_strings()`. N'assouplissez pas la CSP pour contourner ça.
- **Changer de langue recharge la page.** `language_menu()` (dans la barre, `topbar()`) liste `src/lang/` ; `languages.js` y recopie le fragment `#`, que le serveur ne voit pas. Une page qui montre quelque chose qu'un rechargement perdrait passe `languages: false` à `page_start()`, ou appelle `offerLanguages(false)` si c'est le script qui l'affiche.
- **Changer de thème ne recharge pas la page.** Seul l'attribut `media` des éléments `data-scheme` change (`dark.css` et les deux `theme-color`) : `scheme_media()` l'écrit d'après le cookie, `theme.js` applique la même règle sur place, et les deux se modifient ensemble. Le cookie est `HttpOnly` : le script demande `about.php?theme=…` pour que le serveur le pose. Une nouvelle page appelle `theme_headers()` après `language_headers()`.
- **Toute page qui a la barre charge un script qui importe `languages.js` et `theme.js`**, `common.js` le plus souvent. `login.php` n'en chargeait aucun : ses menus ne se fermaient pas. Ce qui doit tenir sans script tient au HTML : les `<details class="menu">` partagent `name="menu"`, et le navigateur n'en laisse qu'un ouvert.
- **Les contextes Chromium des tests fixent leur langue explicitement.** L'interface suit `Accept-Language` et la langue par défaut du navigateur varie d'une image à l'autre : sans `locale:` explicite, les libellés attendus deviennent imprévisibles. Un test de traduction ouvre en plus son propre contexte, sans session, sinon `login.php` redirige vers la page de création.
- **Les tests navigateur partagent l'espace réseau du conteneur applicatif** pour obtenir une origine `127.0.0.1`, donc un contexte sécurisé. Ne remplacez pas ce montage par un drapeau Chromium de contournement : il ne fonctionne pas de façon fiable.
- **Les tests navigateur doivent passer sur Chromium, Firefox et WebKit.** Pas de `newCDPSession()` ni de permission nommée : Chromium seul les connaît, et `chromiumTest()` est réservé à ce que lui seul sait dire. Redimensionner une page `isMobile` bloque Playwright sous Firefox sans erreur : ouvrez un contexte à la bonne largeur. WebKit sous Linux remplace les espaces des noms téléchargés par `_`, avec ou sans StashBin.
- **`view.php` sonde `?meta` avant tout le reste.** Un lecteur qui arrive après la disparition du secret n'atteint donc jamais la requête du payload : c'est pourquoi le journal enregistre la sonde *quand le secret est mort*, et elle seule. La sonde sur un secret vivant, elle, n'est pas une lecture — la compter afficherait « consulté » pour un secret que personne n'a vu.
- **`created` est en secondes.** Deux secrets créés dans la même seconde ne s'ordonnent pas d'eux-mêmes : l'inventaire trie `created DESC, rowid DESC`. Sans le second critère, l'ordre est indéterminé et un test navigateur le voit passer une fois sur deux.
- **La validation HTML5 native empêche l'événement `submit` d'être émis.** Le champ de date porte un `min` : Chromium refuse le formulaire lui-même, le gestionnaire `submit` n'est jamais appelé, et un test qui attend le message de l'application patiente jusqu'au délai d'attente. Le filet applicatif reste indispensable — un navigateur qui ne connaît pas `type="date"` le rend en champ texte et ne valide rien — et pour l'éprouver, un test pose `form.noValidate = true`.
- **Neuf pages sur treize fonctionnent sans JavaScript, quatre ne le peuvent pas.** `login.php`, `logout.php`, `secrets.php`, `account.php`, `tokens.php`, `admin.php`, `users.php`, `invitations.php` et `about.php` sont du HTML et des POST classiques : gardez-les ainsi. `index.php` et `view.php` chiffrent ou déchiffrent, `delete.php` et `invite.php` lisent leur jeton dans le fragment, donc elles portent un `<noscript>` qui le dit. « Chargement… » est écrit par le script, jamais par le HTML — sinon la page promet sans script ce qu'elle ne tiendra pas.
- **Les instants sont écrits en UTC et localisés par le navigateur.** `time_tag()` pose l'instant trois fois dans un même élément — `datetime` pour la machine, `data-stamp` pour le script, et le texte UTC pour qui n'exécute aucun script — et `assets/js/common.js` réécrit ce texte. Ne remplacez pas ça par une conversion côté serveur : il ne connaît pas le fuseau du lecteur. C'est aussi pourquoi `secrets.php` charge le script.
- **PDO lie les paramètres en texte, et SQLite compare par classe de stockage : un entier est *toujours* inférieur à une chaîne.** `COUNT(*) < ?` avec `100` lié en texte est donc vrai quel que soit le compte — le plafond du journal n'a rien plafonné jusqu'à ce qu'on écrive `CAST(? AS INTEGER)`. Les comparaisons sur une colonne (`expires < ?`) y échappent : l'affinité `INTEGER` de la colonne convertit le paramètre. Le piège n'existe que lorsque les deux côtés sont des expressions.
- **Une requête laissée ouverte retient une transaction de lecture WAL.** `$stmt->fetch()` sans `closeCursor()`, puis une écriture sur la même connexion : « database is locked », et `busy_timeout` ne réessaie pas ce refus-là — c'est un conflit d'instantané, pas une attente de verrou. `api.php` ferme le curseur juste après la lecture, et toutes les écritures qui suivent en dépendent.
- **Une exception non rattrapée sortait en trace d'appel sous un statut `200`.** Un plantage passait donc pour un succès, ce qui a masqué la course ci-dessus pendant tout un test. `set_exception_handler()` dans `bootstrap.php` renvoie un `500`, avec le code stable `internal_error` pour l'API et une ligne de texte pour une page ; ne le retirez pas au prétexte que `display_errors` est déjà à `Off` en production.
- **`json_extract()` lève une erreur sur une chaîne vide, pas un `NULL`.** Le payload d'une pierre tombale est effacé (`''`), donc toute lecture JSON de `payload` doit passer par `CASE WHEN json_valid(payload) THEN …`. Sans ce garde-fou, la migration qui remplit `pwd` échoue dès qu'une entrée est terminée — et une base neuve n'en a aucune, donc ça se voit tard.
- **SQLite traverse le payload pour atteindre les colonnes stockées derrière lui.** Lire `expires` ou `burn` d'une ligne dont le chiffré fait 200 Kio, c'est lire 200 Kio. Toute requête qui parcourt `pastes` doit donc être servie par un index couvrant (`pastes_by_owner` pour l'inventaire) ; ajouter une colonne à la liste, c'est l'ajouter à cet index.
- **L'expiration choisie se saisit en deux champs, `date` et `time`.** Un `datetime-local` unique donne un calendrier à Firefox et rien pour l'heure, qu'il faut taper. Les deux champs partent d'aujourd'hui à la minute suivante, et `syncExpiry()` les rafraîchit dès que l'instant qu'ils portent est passé : c'est ce qui évite qu'un formulaire laissé ouvert propose un moment révolu.
- **L'opcache du conteneur revalide toutes les 2 secondes.** Une mutation suivie immédiatement de son test rejoue l'ancien code : l'effet apparaît au tour suivant, et une mutation bien détectée passe pour ignorée — pendant que la précédente fait échouer un test sans rapport. Laissez passer quelques secondes entre l'écriture et l'exécution.
- **Le schéma n'est migré que si `schema_ready()` ne le reconnaît pas.** La question porte sur ce que la migration ajoute **en dernier** (`remembered_logins`, `api_tokens`, `sso_grants`, `login_attempts`, `milestones`, et les colonnes `pwd`, `reads_left`, `is_admin`, `invite_by` et `session_epoch`). Un ajout au schéma se place avant, et la question doit être étendue pour le nommer : sinon les bases existantes ne le reçoivent jamais, alors que tous les tests sur base neuve passent.
- **Le SQL portable s'écrit en deux morceaux, pas en deux dialectes.** Ce que les moteurs épellent différemment vient de `src/db/<pilote>.php` par `sql()` : `integer` (forcer une comparaison numérique), `sequence` (l'ordre d'insertion — `rowid` chez SQLite, une colonne `seq` chez MariaDB et PostgreSQL, qui n'ont pas d'équivalent gratuit). Ces fragments sont interpolés dans la requête : rien qui vienne d'une requête HTTP n'a le droit d'y entrer.
- **`reads` est un mot réservé de MariaDB et de MySQL.** `COUNT(r.id) AS reads` marchait sous SQLite et sortait une erreur de syntaxe ailleurs ; l'alias est `read_count`. Une requête ne vaut pas qu'on se mette à échapper les identifiants.
- **Le niveau d'isolement par défaut d'InnoDB fait poser des verrous d'intervalle sur ce qu'une lecture parcourt.** Le journal des accès s'écrit par un `INSERT … SELECT` qui compte les lignes qu'il s'apprête à ajouter : deux lecteurs simultanés tiennent chacun un verrou partagé sur le même intervalle et veulent chacun y insérer — interblocage, signalé à l'un d'eux comme un échec de lecture de l'auto-incrément (erreur 1467, qui ne dit rien de sa cause). Le pilote MySQL demande `READ COMMITTED`, qui est aussi le comportement de SQLite en WAL. Ne le retirez pas : le test des vingt lecteurs simultanés le rattrape, mais après une demi-heure de recherche.
- **PDO cite les paramètres quand c'est lui qui prépare la requête.** Un `LIMIT ?` cité est une erreur de syntaxe côté MySQL : le pilote coupe `ATTR_EMULATE_PREPARES`, et `secrets.php` lie de toute façon son plafond en `PARAM_INT`. La même option rend les entiers natifs au retour, ce dont `api.php` dépend pour comparer `expires` à `time()`.
- **`JSON_EXTRACT()` de MySQL rend du JSON, pas une valeur SQL.** Un booléen revient en texte `true`, là où SQLite rend `1` — et le drapeau `pwd` du payload a été écrit tantôt en booléen, tantôt en entier. `$jsonBool`, dans la migration du pilote MySQL, accepte les deux.
- **PostgreSQL refuse ce que les autres se contentent de ne pas trouver.** Un texte qui n'est pas de l'UTF-8, ou un entier plus grand que la colonne, sort en erreur 500 ; pire, un octet nul coupe la chaîne, et `alice\0x` devient `alice`. Un texte saisi par un visiteur se vérifie donc avant la requête (`valid_paste_id()`, `verify_credentials()`), et les identifiants numériques sont en `BIGINT`.
- **Active Directory coupe un nom à l'octet nul**, comme PostgreSQL, et beaucoup de serveurs LDAP répondent « succès » à un mot de passe vide : c'est une connexion anonyme. `directory_sign_in()` et `ldap_password_opens()` écartent les deux avant d'envoyer quoi que ce soit.
- **Le bouton de connexion unique est un lien, pas un formulaire** : `form-action 'self'` s'applique aussi aux redirections, et Chromium bloquerait le départ vers le fournisseur.
- **Keycloak refuse toute la connexion (`not_allowed`) si la personne n'a pas droit à l'accès hors ligne** : d'où `'offline' => false`, et `default-roles-example` dans `tests/sso/realm.json`, qu'un import n'attribue pas de lui-même.
- **Un doublon se reconnaît par `is_duplicate()`**, jamais par `23000` : PostgreSQL dit `23505`. Et chez lui, une requête refusée condamne toute la transaction en cours : n'attrapez pas un doublon à l'intérieur d'`atomically()`.
- **MariaDB et MySQL peuvent annuler une transaction parce qu'elle en croise une autre** (erreurs 1213, et 1020 chez MariaDB), et attendent qu'on la rejoue. `atomically()` le fait : ce qu'on lui confie peut donc s'exécuter plusieurs fois et ne doit parler qu'à la base, sans envoyer d'email ni rien écrire ailleurs. Toute écriture sur `pastes` y passe, et `record_read()` n'échoue jamais : à ce moment, un secret à usage unique est déjà détruit.
- **Un navigateur garde nos scripts en cache sans nous demander** tant qu'aucun en-tête ne dit `no-cache` (la configuration du serveur, que rien ne garantit : pas de `.htaccess`, il coupe tout `/assets/` là où Apache n'autorise pas `FileInfo`), et recharger la page n'y change rien sous Chromium. `asset()` donne donc au script d'une page une adresse qui suit le fichier ; les modules qu'il importe, eux, gardent la leur : en changer un d'une façon que l'ancien script ne supporte pas demande un nouveau nom de fichier. Une page d'aujourd'hui peut donc tourner avec le module d'hier. D'où le format des fichiers dans un module neuf (`content.js`), le champ révélé par le script et non par le HTML, et surtout `v=3` à la lecture : l'API répond `409 outdated_page` **avant** `claim_burned()`, sinon un vieux script détruirait un secret qu'il ne sait pas lire. Un nouveau format suit la même règle, et `view.php` ne cache rien qu'un ancien script ne saurait pas montrer. Reste un cas assumé : une page de lecture ouverte avant la mise à jour dépense une lecture comptée sans la demander, jamais la dernière.
- **La base du serveur doit exister avant le démarrage ; les tables, non.** StashBin les crée, mais créer une base demande un privilège qu'une application n'a pas à détenir. `tests/run.sh --db mariadb` recrée la base vide entre chaque suite, exactement comme il efface le volume SQLite.
- **PowerShell 5.1 ne lit pas tout ce que PowerShell 7 accepte** : un indice à virgule (`$grid[$y, $x]`) dans un appel de méthode empêchait `stash.ps1` entier de se charger, et rien sous Linux ne le voit. Seul le job Windows de la CI fait foi.
- **`openssl enc` refuse AES-GCM, la bibliothèque non** : sans le paquet `cryptography`, `stash.py` appelle `libcrypto` par `ctypes`. Jamais sous macOS, qui tue le programme.
- **Chercher du code source PHP dans une réponse HTTP ne prouve rien** : le serveur l'exécute, il ne l'affiche pas. Pour vérifier qu'un fichier n'est pas servi, on exige un statut d'erreur. De même, un test qui lit `#status` dans `view.php` attend le message voulu (`statusSays()`), sinon il lit « Chargement… ».
- **Un réglage lu au démarrage se teste avec `with_instance()`** (`tests/lib.php`), une seconde instance sur la même base ; une course, avec `at_once()`. Côté navigateur, `tests/run.sh` démarre une instance qui impose des règles sur le port 8098 (`tests/browser/rules.mjs`).
- **Ne restaurez jamais un fichier par `git checkout` pendant une mutation de test** tant que le travail n'est pas commité : les fichiers nouveaux ne sont pas connus de git, et les fichiers modifiés reviennent à `HEAD`, pas à l'état d'avant la mutation. Commitez d'abord, mutez ensuite.

## Organisation

```
config.php          valeurs littérales : authentification, expirations, taille
                    max, base de données, langue de repli ; surcharges
                    d'environnement dans env_overrides() de src/config.php
public/             document root — pages, api.php, assets/
  secrets.php         inventaire du créateur : états, journal des accès
  admin.php           état et santé de l'instance ; users.php, les comptes ;
                      invitations.php, créer un utilisateur et gérer les liens en attente
  about.php           but, version, licence, GitHub ; manifest.php, l'installation sur mobile
  invite.php          choisir son mot de passe par un lien ; account.php, le changer
  tokens.php          créer et révoquer ses tokens d'API
  assets/style.css    couleurs, formulaires, boutons, messages ; app.css, la barre,
                      les listes et l'administration ; dark.css, les couleurs sombres
  assets/js/crypto.js toute la cryptographie navigateur, sans toucher à la page ;
                      content.js, texte et fichiers réunis avant chiffrement ;
                      upload.js, l'envoi qui dit où il en est ;
                      qr.js, le QR code du lien, dessiné sur place, sans toucher à la page ;
                      à côté, un module par page, et common.js pour le partagé
src/bootstrap.php   charge les fichiers de domaine ci-dessous, rien d'autre
src/config.php      réglages et surcharges          src/request.php     requête, adresse, proxy
src/database.php    connexion, schéma, fragments    src/response.php    en-têtes, réponses JSON
src/session.php     session, droits, CSRF           src/html.php        échappement, squelette de page
src/credentials.php mots de passe, invitations      src/i18n.php        langue
src/accounts.php    comptes                         src/inventory.php   secrets d'un créateur
src/encryption.php  chiffrement pour un programme   src/tokens.php      tokens d'API
src/pastes.php      vie d'un secret                 src/maintenance.php purge, cron
src/rules.php       règles imposées aux nouveaux secrets
src/theme.php       clair ou sombre
src/ldap.php        questions à l'annuaire          src/directory.php   comptes de l'annuaire
src/oidc.php        questions au fournisseur SSO    src/sso.php         connexion unique
src/health.php      contrôles de santé              src/mail.php        envoi d'une invitation
src/db/             un fichier par moteur offert ; sqlite.php documente le contrat
src/lang/           un fichier par langue offerte ; fr.php fait référence
bin/user.php        gestion des comptes en CLI
bin/purge.php       efface ce qui a expiré, pour cron
bin/directory.php   dit si l'annuaire est utilisable
bin/sso.php         dit si la connexion unique est utilisable
clients/            créer un secret depuis un script ou un terminal : stash.py, stash.ps1
                    et stash.php, mêmes options, un seul fichier chacun, aucun lien avec
                    src/ ; stash.ps1 reste en ASCII, PowerShell 5.1 le lirait mal
containers/         banc d'essai PHP 8.3→8.6 × Apache/nginx
docs/               administration, API, structure, en deux langues
tests/              jeu de test — voir tests/README.md
data/               base SQLite (ignorée par git)
```

Une fonction va dans le fichier de son domaine, jamais dans `bootstrap.php`. Pas d'autoloader, pas de hiérarchie de classes : des fonctions, et un fichier par sujet. Les règles qui tiennent l'ensemble :

- **Une page ne contient ni SQL ni règle métier.** Elle lit la requête, appelle `src/`, affiche. Le squelette HTML vient de `page_start()` et `page_end()`.
- **Un fichier qui dépasse 300 lignes environ se découpe**, par sujet et non par taille. N'ouvrez pas pour autant un fichier pour trois lignes : cherchez d'abord le domaine qui les accueille.
- **Un nouveau domaine s'ajoute à la liste de `bootstrap.php`.** Rien ne s'y exécute au chargement, donc l'ordre n'importe pas : gardez-le ainsi.
- **L'interface tient en quelques pièces, réutilisez-les** : la barre `topbar()` (appelée par `page_start()`), `.card` et `.stack` pour disposer, `.list` et `.row` pour toute liste, `<details>` pour tout ce qui se déplie. Un seul bouton plein par page, pour ce que la page sert à faire ; les autres sont `.quiet`, et `.danger` pour ce qui détruit. Les couleurs viennent des variables de `style.css`, et leur valeur sombre de `dark.css` : les deux se modifient ensemble. Pas d'emoji. Une action irréversible ne part jamais d'un seul appui : dans l'inventaire il faut déplier l'entrée ; sur un compte, supprimer et nommer administrateur passent par `confirm_dialog()`, un `<dialog>` ouvert par les attributs `command`/`commandfor`, donc sans script (`common.js` ne fait que suppléer les navigateurs plus anciens).
- **Le JavaScript est en modules ES**, sans étape de compilation. `crypto.js` n'importe rien et ne touche pas au DOM.
- `src/lang/` et `src/db/` déclinent un contrat, l'un connu de `src/i18n.php`, l'autre de `src/database.php`. Ajouter une langue ou un moteur, c'est y déposer un fichier, sans toucher au code.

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

## Git

- Ne committez pas sur `main` : créez une branche, puis proposez une pull request. GitHub protège `main` : ni poussée forcée ni suppression, et une fusion attend les 14 jobs de `tests.yml`. En renommer un oblige à changer cette règle, sinon plus rien ne fusionne.
- Ne committez et ne poussez que si on vous le demande.
- Messages de commit, titres et corps de pull request en anglais, à l'impératif ou au substantif, avec un corps qui explique le *pourquoi* quand il n'est pas évident.
