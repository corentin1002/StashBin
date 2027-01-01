# 🔐 StashBin

*[English](README.md) · **Français***

> Partage de secrets chiffrés de bout en bout — la création est réservée aux utilisateurs autorisés (ou ouverte à tous, au choix), la lecture est ouverte à quiconque possède le lien.

Inspiré de [PrivateBin](https://github.com/PrivateBin/PrivateBin), avec une différence clé : **seuls les comptes authentifiés peuvent créer des secrets**. Il ne s'agit pas d'un fork : le code est une réécriture complète et indépendante, sans aucune ligne reprise du projet d'origine. Aucun framework, aucune dépendance Composer — du PHP, SQLite (ou MariaDB, MySQL, PostgreSQL) et le WebCrypto du navigateur.

---

## ✨ Fonctionnalités

- **Chiffrement de bout en bout** — le texte est chiffré dans le navigateur (AES-256-GCM) ; le serveur ne stocke que du chiffré et ne peut jamais lire les secrets.
- **Des fichiers joints** — certificats, clés, documents, avec ou sans texte, jusqu'à 50 à la fois. Leurs noms et leur contenu sont chiffrés avec le texte : le serveur ne sait même pas qu'il y en a. Un peu plus de 10 Mio en tout par défaut (`max_size`), si PHP en accepte autant ; une page montre où en est l'envoi.
- **Création authentifiée** — comptes utilisateurs gérés depuis l'interface ou en CLI ; sans compte, impossible de créer un secret. Désactivable d'une ligne (`'auth' => false`) pour une instance ouverte, quand l'accès est déjà restreint autrement.
- **Lecture par lien** — la clé de déchiffrement voyage dans le fragment `#` de l'URL, jamais envoyé au serveur.
- **Mot de passe optionnel** — mélangé à la clé lors de la dérivation (PBKDF2-SHA256, 600 000 itérations) ; sans lui, le lien seul ne suffit pas. La page et les clients peuvent en générer un, et le donnent à côté du lien.
- **Expiration** — de 1 heure à 30 jours, ou une date et une heure précises, purge automatique.
- **Un nombre de lectures** — une seule sauf avis contraire, quelques-unes, un nombre précis jusqu'à 100, ou sans limite ; la dernière détruit le secret. Un écran de confirmation précède chacune, pour qu'aucune ne se perde par erreur.
- **Des règles, si vous en voulez** — une durée maximale, un nombre de lectures maximal : fixées dans `config.php`, elles valent pour le site comme pour l'API.
- **Un QR code du lien** — pour quelqu'un à côté de vous, qui le scanne avec son téléphone. Le navigateur le dessine, et ne le montre que si vous le dépliez : le serveur ne voit jamais le lien.
- **Suppression à tout moment** — depuis la liste de vos secrets. Un programme reçoit aussi un lien de suppression, utilisable uniquement par un utilisateur connecté.
- **Interface multilingue** — français, anglais et allemand, choisis d'après la langue du navigateur ou par le menu en haut de chaque page ; ajouter une langue, c'est déposer un fichier dans `src/lang/`.
- **Clair ou sombre** — selon le système, ou selon le choix fait par le menu en haut de chaque page.
- **Annuaire d'entreprise** — chacun se connecte avec son mot de passe Active Directory ou LDAP, et perd l'accès en partant.
- **Connexion unique** — ou par la page de connexion de l'entreprise, avec OpenID Connect : Microsoft Entra ID, Google Workspace, Okta, Keycloak…
- **La base de votre choix** — SQLite par défaut, sans rien à installer ni à faire tourner ; MariaDB, MySQL ou PostgreSQL quand vous en avez déjà une. Ajouter un moteur, c'est déposer un fichier dans `src/db/`.
- **Utilisable sur téléphone** — du CSS simple, aucun framework : la mise en page se replie jusqu'à un écran de 360 px, les champs restent à 16 px pour que Safari iOS ne zoome pas à la mise au point, et les cibles tactiles atteignent 44 px.
- **Installable** — un téléphone l'ajoute à son écran d'accueil comme une application, depuis le menu du navigateur ou le bouton que StashBin affiche quand le navigateur le permet. Rien n'est gardé sur l'appareil : le réseau reste nécessaire.
- **Une API, si vous l'ouvrez** — fermée par défaut. Un script crée alors des secrets avec un token, que chaque utilisateur crée, limite dans le temps et révoque. Il chiffre de son côté, avec un petit client fourni pour Python, PowerShell ou PHP, ou laisse ce soin au serveur si vous l'autorisez.
- **Un inventaire pour chaque créateur** — chaque secret créé, désigné par l'identifiant que porte son lien, avec son état (jamais ouvert, ouvert *n* fois, détruit après ouverture, supprimé, expiré), le journal des accès reçus, un bouton de suppression tant qu'il vit, et un bouton unique pour vider d'un coup toutes les entrées terminées. Les dates s'affichent dans votre fuseau horaire. Les secrets ne sont jamais consultables depuis cette page : leur clé n'a pas quitté le navigateur qui les a créés.
- **Une administration** — créer des utilisateurs et leur remettre un lien à usage unique, par email si vous le souhaitez, désactiver ou supprimer des comptes, nommer des administrateurs ; une page de santé contrôle l'installation et dit quoi corriger, tâche cron comprise. Un administrateur voit combien de secrets possède un compte, jamais lesquels ni qui les a lus.

## 🔍 Comment ça marche

```
┌─ Navigateur (créateur) ─────────────┐         ┌─ Serveur ────────────────┐
│ clé aléatoire K (256 bits)          │         │                          │
│ + mot de passe optionnel            │  POST   │ stocke le chiffré,       │
│ → PBKDF2 → AES-256-GCM → chiffré ───┼────────▶│ ne voit jamais K ni le   │
│                                     │         │ mot de passe             │
│ lien = view.php?id=xxx#K            │         └──────────────────────────┘
└─────────────────────────────────────┘
                                                ┌─ Navigateur (lecteur) ───┐
   Le fragment #K n'est jamais transmis         │ lit K dans l'URL,        │
   au serveur : il reste dans le navigateur.    │ déchiffre localement     │
                                                └──────────────────────────┘
```

| Étape | Détail |
|---|---|
| Chiffrement | AES-256-GCM, IV 96 bits aléatoire |
| Dérivation de clé | PBKDF2-SHA256, 600 000 itérations, sel 128 bits |
| Clé d'URL | 256 bits aléatoires, encodés base64url dans le fragment `#` |
| Stockage | SQLite, MariaDB, MySQL ou PostgreSQL : payload chiffré + métadonnées (expiration, lectures restantes) |

## 🚀 Démarrage rapide

### Avec Podman (recommandé pour tester)

```bash
./containers/stashbin.sh up          # PHP 8.4 + Apache
./containers/stashbin.sh user alice  # créer un compte
```

→ **http://127.0.0.1:8081**

Le code est monté depuis le projet : toute modification est visible immédiatement, sans rebuild. La base SQLite vit dans un volume, hors du code.

```bash
./containers/stashbin.sh up 8.5 nginx  # autre version, autre serveur
DB=mariadb ./containers/stashbin.sh up # sur un serveur MariaDB, démarré à côté (ou postgresql)
./containers/stashbin.sh down          # arrêter
./containers/stashbin.sh reset         # repartir de zéro
./containers/stashbin.sh clean         # tout retirer une fois terminé
```

`./containers/stashbin.sh test` rejoue le parcours complet — connexion, création, relecture, destruction après lecture — sur les huit combinaisons de version et de serveur. Voir [`containers/README.md`](containers/README.md).

### Avec PHP seul

Prérequis : PHP ≥ 8.1 avec `pdo_sqlite` (`php-cli` + `php-pdo` sur Fedora, `php-cli` + `php-sqlite3` sur Debian/Ubuntu), ou `pdo_mysql` pour MariaDB et MySQL, ou `pdo_pgsql` pour PostgreSQL. La base doit être SQLite ≥ 3.25, MariaDB ≥ 10.2, MySQL ≥ 8.0 ou PostgreSQL ≥ 10 ; les tests tournent sur MariaDB 11, MySQL 8.4 et PostgreSQL 18. Aucune dépendance Composer.

```bash
php bin/user.php add alice          # créer un compte autorisé
php -S localhost:8080 -t public     # serveur de développement
```

## 📚 Documentation

| Pour… | Lire |
|---|---|
| installer, mettre à jour, sauvegarder et restaurer | [DEPLOYMENT.fr.md](DEPLOYMENT.fr.md) |
| gérer les utilisateurs, changer un réglage, relier une base de données, un annuaire d'entreprise ou la connexion unique | [docs/ADMINISTRATION.fr.md](docs/ADMINISTRATION.fr.md) |
| créer des secrets depuis un script ou un terminal | [docs/API.fr.md](docs/API.fr.md) |
| se repérer dans le code | [docs/STRUCTURE.fr.md](docs/STRUCTURE.fr.md) |
| essayer plusieurs versions de PHP et serveurs web | [containers/README.md](containers/README.md) (en anglais) |
| lancer les tests, ou en écrire un | [tests/README.md](tests/README.md) (en anglais) |
| proposer une modification, et connaître les règles | [CONTRIBUTING.md](CONTRIBUTING.md) (en anglais) |
| signaler une faille, en privé | [SECURITY.md](SECURITY.md) (en anglais) |
| savoir ce qui a changé | [CHANGELOG.md](CHANGELOG.md) (en anglais) |

## 📦 Déploiement en production

**[DEPLOYMENT.fr.md](DEPLOYMENT.fr.md) donne la procédure pas à pas** : installer sur un serveur, avec Apache ou nginx, mettre à jour, sauvegarder, restaurer.

> **⚠️ Deux règles impératives**
> 1. Le document root doit pointer sur **`public/`**, jamais sur la racine du projet (sinon `config.php` et la base SQLite seraient exposés).
> 2. Servez en **HTTPS** : les navigateurs ne chiffrent pas en HTTP simple. Dès qu'une page a été ouverte en HTTPS, StashBin y renvoie de lui-même le HTTP simple, et tous les liens qu'il donne sont en `https://`.

Le dossier `data/` doit être accessible en écriture par l'utilisateur PHP (`www-data`, `apache`…) — avec SQLite, qui est le défaut ; sur un serveur de base de données, il n'y a rien à y écrire.

## ✅ Compatibilité

Vérifiée par exécution du parcours applicatif complet, sans aucune dépréciation ni avertissement :

| PHP | 8.3 | 8.4 | 8.5 | 8.6 |
|---|:-:|:-:|:-:|:-:|
| Compatible | ✅ | ✅ | ✅ | ✅ |

Sous **Apache + mod_php** comme sous **nginx + PHP-FPM** (testé de 8.3 à 8.6 pour les deux serveurs). Les tests tournent aussi sur 8.1 ; 8.2 devrait fonctionner.

**8.5 et 8.6 sont les choix recommandés** : 8.3 ne reçoit plus que des correctifs de sécurité (jusqu'au 31 décembre 2027), et 8.4 de même à partir de 2027 (jusqu'au 31 décembre 2028).

Un détail à connaître en montant depuis PHP 8.3 : à partir de 8.4, le coût bcrypt par défaut de `password_hash()` passe de 10 à 12. Les comptes existants continuent de fonctionner sans intervention, et passent au nouveau coût à leur prochaine connexion.

## 🛡 Modèle de sécurité

- Le serveur ne voit **jamais** le contenu en clair, la clé, ni le mot de passe optionnel. Une exception, désactivée par défaut : avec `server_encryption`, un programme peut lui confier un secret à chiffrer. Il n'en garde rien, mais il le voit.
- **Les fichiers joints ne sont jamais analysés contre les virus** : le serveur ne peut pas les lire, et la page le dit à qui ouvre le lien. Ils sont rangés en base comme tout secret, jamais sous forme de fichiers : rien d'eux ne peut s'exécuter sur le serveur. Côté lecteur, leurs noms sont débarrassés des dossiers, des caractères invisibles et de tout ce qui déguiserait une extension, ils ne sont proposés qu'en téléchargement, et l'avertissement est plus ferme pour les programmes et les documents à macros.
- Créer un secret exige un compte ; lire n'exige que le lien (+ mot de passe éventuel).
- Supprimer exige d'être connecté **et**, soit de posséder le jeton remis au créateur, soit d'être le propriétaire du secret. L'un ne vaut jamais l'autre : un lien de suppression qui fuit est inutilisable par un inconnu, et un inconnu connecté ne peut pas supprimer ce qui ne lui appartient pas. Ouvrir le lien de suppression ne supprime rien : il mène à une page avec un bouton, et le jeton voyage derrière le `#`, si bien que ni un aperçu de lien ni un journal d'accès ne s'en emparent.
- Ces deux dernières règles tombent — et seulement elles — si l'exploitant met `'auth' => false` : c'est un choix explicite, jamais le défaut livré.
- **Ce que le serveur sait**, et il vaut mieux le savoir : quel compte a créé quel secret, et pour chaque accès la date, l'adresse IP du lecteur telle que vue par le serveur web, et le navigateur qu'il déclare. Rien ne décrit le contenu — pas même une étiquette — et ce journal existe pour répondre à « est-ce qu'il l'a lu ? ». L'entrée vit tant que son créateur la garde, mais l'adresse et le navigateur sont effacés après `access_log_days` (90 par défaut), et la page de lecture dit au lecteur ce qui est enregistré. Une instance sans authentification n'écrit ni propriétaire, ni journal à elle. Votre serveur web tient aussi le sien : voir [ce qui est gardé, et combien de temps](docs/ADMINISTRATION.fr.md#ce-qui-est-gardé-et-combien-de-temps).
- Un administrateur voit des totaux, jamais les secrets d'un autre compte ni qui les a lus, et ne peut modifier aucun réglage depuis l'interface : ils restent dans `config.php`. Il peut en revanche créer un lien de réinitialisation pour n'importe quel compte et s'en servir lui-même ; le propriétaire s'en apercevrait, son mot de passe cessant de fonctionner. Un lien cesse de fonctionner quand l'administrateur qui l'a émis est rétrogradé, désactivé ou supprimé, et la personne visée l'annule en changeant elle-même son mot de passe.
- Un secret à usage unique est revendiqué par une écriture conditionnelle avant d'être servi, pour que des lecteurs simultanés ne puissent pas en repartir chacun avec une copie. Un secret qui autorise plusieurs lectures les décompte de la même façon : si vingt personnes en ouvrent un qui en permet trois, trois le reçoivent. Le chiffré est effacé dès que la page du lecteur l'a affiché, et **dix minutes après son envoi au plus tard** : d'ici là, la page qui l'a demandé, et elle seule, peut le redemander si la connexion a été coupée. Passé ce délai il n'est plus donné à personne, mais sans la [purge](docs/ADMINISTRATION.fr.md#purge) ses octets restent dans la base jusqu'à la prochaine visite.
- JavaScript est nécessaire pour créer et pour lire un secret, puisque c'est là que le chiffrement a lieu, et pour suivre un lien de suppression ou d'invitation, dont le jeton est derrière le `#`. Les pages concernées le disent quand il est désactivé. La connexion, l'inventaire et l'administration fonctionnent sans. Une exception : un navigateur antérieur aux commandes de `<dialog>` (2025) a besoin du script pour promouvoir ou supprimer un compte depuis l'interface ; `bin/user.php` fait les deux.
- Un token d'API crée des secrets et n'ouvre rien d'autre. Il s'affiche une seule fois et est stocké haché ; seul son propriétaire sait qu'il existe, et désactiver le compte le supprime.
- « Rester connecté » n'agit que si on le coche. Il laisse un cookie valable 30 jours à partir de la connexion, dont le serveur ne garde qu'une empreinte. Se déconnecter l'annule ; changer le mot de passe ou désactiver le compte l'annule sur tous les navigateurs.
- Sessions `HttpOnly`/`SameSite`, jetons CSRF, CSP stricte, mots de passe hachés (`password_hash`).

### Ce contre quoi il protège, et ce contre quoi il ne peut rien

| Si quelqu'un… | il obtient |
|---|---|
| vole la base de données, ou une de ses sauvegardes | Du chiffré, sans les clés. Qui a créé quoi, qui l'a lu et quand, en clair |
| gère le serveur et se contente de regarder | La même chose. Un administrateur du site ne voit que des totaux |
| **prend le contrôle du serveur**, ou le gère avec de mauvaises intentions | **Tout ce qui est créé ou ouvert à partir de là, mot de passe compris** : c'est le serveur qui fournit le script qui chiffre, et il peut en fournir un autre. Ce qui a été créé avant reste fermé, sauf si on l'ouvre de nouveau |
| entre dans la boîte mail ou la messagerie où le lien a été envoyé | Le secret, tant que le lien fonctionne. D'où une seule lecture, une expiration courte, et le mot de passe envoyé par un autre moyen |
| s'assoit ensuite devant l'ordinateur du lecteur | Le lien, que le navigateur garde dans son historique et recopie parfois sur d'autres appareils. Il n'ouvre plus rien une fois le secret détruit, mais un secret sans limite de lectures s'ouvre jusqu'à son expiration |

Les [clients](docs/API.fr.md) destinés aux scripts chiffrent avec leur propre code : un serveur dont on a pris le contrôle ne peut pas lire ce qu'ils envoient.

## 🧪 Tests

```bash
./tests/run.sh              # plusieurs centaines de tests, quelques minutes
./tests/run.sh --db mariadb # les mêmes suites contre MariaDB (ou mysql, postgresql)
./tests/run.sh --help   # options : version, serveur, base, matrice complète…
```

Le lanceur démarre une instance neuve, joue les sept suites et détruit tout : rien à préparer, rien à nettoyer. Le code de sortie vaut `0` si et seulement si tout passe.

Les tests navigateur exercent la partie que rien d'autre ne couvre — `deriveKey`, `seal`, `open` — et vérifient qu'un chiffré altéré d'un seul bit est rejeté. L'ensemble est éprouvé par mutation : chaque fonctionnalité est cassée volontairement, et un test doit s'en apercevoir. Voir [`tests/README.md`](tests/README.md).

## 📄 Licence

Distribué sous licence [MIT](LICENSE).

StashBin est une implémentation indépendante, écrite à partir de zéro. Le projet
[PrivateBin](https://github.com/PrivateBin/PrivateBin) (licence zlib/libpng) en a
inspiré le concept et le modèle de sécurité, mais aucun code n'en est issu : la
mention ci-dessus est un remerciement, pas une obligation de licence.
