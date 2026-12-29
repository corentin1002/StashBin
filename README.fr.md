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
- **Mot de passe optionnel** — mélangé à la clé lors de la dérivation (PBKDF2-SHA256, 600 000 itérations) ; sans lui, le lien seul ne suffit pas.
- **Expiration** — de 1 heure à jamais, ou une date et une heure précises, purge automatique.
- **Un nombre de lectures** — une, quelques-unes, un nombre précis jusqu'à 100, ou sans limite ; la dernière détruit le secret. Un écran de confirmation précède chacune, pour qu'aucune ne se perde par erreur.
- **Un QR code du lien** — pour quelqu'un à côté de vous, qui le scanne avec son téléphone. Le navigateur le dessine, et ne le montre que si vous le dépliez : le serveur ne voit jamais le lien.
- **Lien de suppression** — remis au créateur, utilisable uniquement par un utilisateur connecté.
- **Interface multilingue** — français, anglais et allemand, choisis d'après la langue du navigateur ou par le menu en haut de chaque page ; ajouter une langue, c'est déposer un fichier dans `src/lang/`.
- **Clair ou sombre** — selon le système, ou selon le choix fait par le menu en haut de chaque page.
- **Annuaire d'entreprise** — chacun se connecte avec son mot de passe Active Directory ou LDAP, et perd l'accès en partant.
- **Connexion unique** — ou par la page de connexion de l'entreprise, avec OpenID Connect : Microsoft Entra ID, Google Workspace, Okta, Keycloak…
- **La base de votre choix** — SQLite par défaut, sans rien à installer ni à faire tourner ; MariaDB, MySQL ou PostgreSQL quand vous en avez déjà une. Ajouter un moteur, c'est déposer un fichier dans `src/db/`.
- **Utilisable sur téléphone** — du CSS simple, aucun framework : la mise en page se replie jusqu'à un écran de 360 px, les champs restent à 16 px pour que Safari iOS ne zoome pas à la mise au point, et les cibles tactiles atteignent 44 px.
- **Installable** — un téléphone l'ajoute à son écran d'accueil comme une application, depuis le menu du navigateur ou le bouton que StashBin affiche quand le navigateur le permet. Rien n'est gardé sur l'appareil : le réseau reste nécessaire.
- **Une API** — un script crée des secrets avec un token, que chaque utilisateur crée, limite dans le temps et révoque. Il chiffre de son côté, avec un petit client fourni pour Python, PowerShell ou PHP, ou laisse ce soin au serveur si vous l'autorisez.
- **Un inventaire pour chaque créateur** — chaque secret créé, désigné par l'identifiant que porte son lien, avec son état (jamais consulté, consulté *n* fois, détruit après lecture, supprimé, expiré), le journal des accès reçus, un bouton de suppression tant qu'il vit, et un bouton unique pour vider d'un coup toutes les entrées terminées. Les dates s'affichent dans votre fuseau horaire. Les secrets ne sont jamais consultables depuis cette page : leur clé n'a pas quitté le navigateur qui les a créés.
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

## 🧪 Tests

```bash
./tests/run.sh              # 698 tests, quelques minutes
./tests/run.sh --db mariadb # les mêmes suites contre MariaDB (ou mysql, postgresql)
./tests/run.sh --help   # options : version, serveur, base, matrice complète…
```

Le lanceur démarre une instance neuve, joue les sept suites et détruit tout : rien à préparer, rien à nettoyer. Le code de sortie vaut `0` si et seulement si tout passe.

| Suite | Tests | Portée |
|---|--:|---|
| Unitaire | 168 | Fonctions de `src/` : échappement, configuration, surcharges d'environnement, choix du moteur, schéma, purge, CSRF, langue |
| API | 153 | Règles métier via HTTP : stockage, authentification, validation, durées de vie, nombre de lectures, suppression, codes d'erreur |
| Sécurité | 100 | Rien hors de `public/`, en-têtes, fixation de session, stockage haché, injections, choix de la langue |
| Instance ouverte | 27 | Second conteneur sans authentification : création libre, CSRF toujours exigée, garanties inchangées |
| Annuaire d'entreprise | 42 | Connexion depuis OpenLDAP et Active Directory (Samba), départs, pannes, homonymes |
| Connexion unique | 24 | Connexion par Keycloak et par un fournisseur scénarisé, falsifications, départs, pannes |
| Navigateur | 184 | Chromium réel, puis Firefox et WebKit, le moteur de Safari : cryptographie de bout en bout, parcours d'interface, langue servie |

Les tests navigateur exercent la partie que rien d'autre ne couvre — `deriveKey`, `encryptText`, `decryptPayload` — et vérifient qu'un chiffré altéré d'un seul bit est rejeté. L'ensemble est éprouvé par mutation : chaque fonctionnalité est cassée volontairement, et un test doit s'en apercevoir. Voir [`tests/README.md`](tests/README.md).

### Avec PHP seul

Prérequis : PHP ≥ 8.1 avec `pdo_sqlite` (`php-cli` + `php-pdo` sur Fedora, `php-cli` + `php-sqlite3` sur Debian/Ubuntu), ou `pdo_mysql` pour MariaDB et MySQL, ou `pdo_pgsql` pour PostgreSQL. La base doit être SQLite ≥ 3.25, MariaDB ≥ 10.2, MySQL ≥ 8.0 ou PostgreSQL ≥ 10 ; les tests tournent sur MariaDB 11, MySQL 8.4 et PostgreSQL 18. Aucune dépendance Composer.

```bash
php bin/user.php add alice          # créer un compte autorisé
php -S localhost:8080 -t public     # serveur de développement
```

## ✅ Compatibilité

Vérifiée par exécution du parcours applicatif complet, sans aucune dépréciation ni avertissement :

| PHP | 8.3 | 8.4 | 8.5 | 8.6 |
|---|:-:|:-:|:-:|:-:|
| Compatible | ✅ | ✅ | ✅ | ✅ |

Sous **Apache + mod_php** comme sous **nginx + PHP-FPM** (testé de 8.3 à 8.6 pour les deux serveurs). Les tests tournent aussi sur 8.1 ; 8.2 devrait fonctionner.

**8.5 et 8.6 sont les choix recommandés** : 8.3 ne reçoit plus que des correctifs de sécurité (jusqu'au 31 décembre 2027), et 8.4 de même à partir de 2027 (jusqu'au 31 décembre 2028).

Un détail à connaître en montant depuis PHP 8.3 : à partir de 8.4, le coût bcrypt par défaut de `password_hash()` passe de 10 à 12. Les comptes existants continuent de fonctionner sans intervention, et passent au nouveau coût à leur prochaine connexion.

## 📦 Déploiement en production

**[DEPLOYMENT.md](DEPLOYMENT.md) (en anglais) donne la procédure pas à pas** : installer sur un serveur, mettre à jour, sauvegarder, restaurer. Ce qui suit en est le résumé.

> **⚠️ Deux règles impératives**
> 1. Le document root doit pointer sur **`public/`**, jamais sur la racine du projet (sinon `config.php` et la base SQLite seraient exposés).
> 2. Servez en **HTTPS** : les navigateurs ne chiffrent pas en HTTP simple. Dès qu'une page a été ouverte en HTTPS, StashBin y renvoie de lui-même le HTTP simple, et tous les liens qu'il donne sont en `https://`.

Le dossier `data/` doit être accessible en écriture par l'utilisateur PHP (`www-data`, `apache`…) — avec SQLite, qui est le défaut ; sur un serveur de base de données, il n'y a rien à y écrire.

<details>
<summary><strong>Exemple Apache</strong></summary>

```apache
<VirtualHost *:443>
    ServerName stash.example.com
    DocumentRoot /var/www/StashBin/public
    <Directory /var/www/StashBin/public>
        Require all granted
    </Directory>
    # Demande mod_headers. Sans cela, une page peut tourner avec les scripts
    # d'hier après une mise à jour.
    <Location /assets/>
        Header set Cache-Control "no-cache"
    </Location>
    # + configuration SSL
</VirtualHost>
```
</details>

<details>
<summary><strong>Exemple nginx</strong></summary>

```nginx
server {
    listen 443 ssl;
    server_name stash.example.com;
    root /var/www/StashBin/public;
    index index.php;

    # Impératif : nginx limite les corps de requête à 1 Mio par défaut et
    # renvoie un 413 au-delà. Sans cette ligne, tout secret dépassant 1 Mio
    # serait rejeté avant d'atteindre PHP, alors que config.php en autorise
    # 14 Mio. Gardez cette valeur au-dessus de `max_size`.
    client_max_body_size 16m;

    location / {
        try_files $uri $uri/ =404;
    }

    # Le navigateur demande avant de réutiliser un script : après une mise à
    # jour, une page ne doit pas tourner avec celui d'hier.
    location /assets/ {
        add_header Cache-Control "no-cache";
    }

    location ~ \.php$ {
        # try_files avant fastcgi_pass : sans lui, une URL de la forme
        # /inexistant/x.php peut faire exécuter un autre fichier.
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```
</details>

## 👥 Gestion des utilisateurs

Le premier compte se crée en ligne de commande — la page de connexion dit comment tant qu'il n'y en a aucun — et il est administrateur. Ensuite, tout se passe dans l'interface : l'**Administration** a trois onglets. **État** montre l'état de l'instance. **Utilisateurs** gère les comptes ; nommer un administrateur et supprimer un compte demandent une confirmation. **Invitations** crée les comptes et remet un lien par lequel chacun choisit son propre mot de passe — il sert une fois, pendant `invitation_hours` — puis liste les liens en attente, pour les renouveler ou les annuler. Le même lien réinitialise un mot de passe oublié. Personne ne peut y agir sur son propre compte : il reste donc toujours un administrateur.

À la mise à jour d'une instance qui n'a qu'un compte, celui-ci devient administrateur. S'il y en a plusieurs, rien ne dit lequel l'est : désignez-le avec `promote`.

**Envoyer le lien par email** — renseignez dans `mail_from` l'adresse d'expédition. La page qui affiche un nouveau lien propose alors de l'envoyer, dans l'une des langues offertes. Les messages passent par le programme de messagerie réglé dans PHP (`sendmail_path`), souvent absent d'un conteneur : installez-y `msmtp` ou un équivalent. L'adresse du destinataire n'est pas enregistrée. Qui peut lire cette boîte peut utiliser le lien, une fois, jusqu'à son expiration.

La ligne de commande fait la même chose, et sert de recours quand plus personne ne peut administrer l'instance :

```bash
php bin/user.php add <nom>      # créer un compte
php bin/user.php passwd <nom>   # changer le mot de passe
php bin/user.php del <nom>      # révoquer
php bin/user.php promote <nom>  # le nommer administrateur (l'inverse : demote)
php bin/user.php disable <nom>  # le fermer sans rien perdre (l'inverse : enable)
php bin/user.php list           # lister
```

En conteneur, les mêmes sous-commandes passent par le script du banc d'essai, qui les exécute sous l'identité `www-data` :

```bash
./containers/stashbin.sh user add alice
./containers/stashbin.sh user passwd alice
./containers/stashbin.sh user del alice
./containers/stashbin.sh user list
```

> L'identité compte : un compte créé en `root` rend la base inaccessible en écriture au serveur web, et la panne n'apparaît qu'au moment de créer un secret — pas à la connexion.

### Purge

Personne ne peut lire un secret après son expiration, mais son chiffré n'est effacé que lorsque quelqu'un se sert de l'instance. Si elle est peu fréquentée, ajoutez une tâche cron, sous l'identité du serveur web, par exemple dans `/etc/cron.d/stashbin` :

```cron
*/15 * * * *  www-data  php /var/www/StashBin/bin/purge.php
```

La page d'administration donne la ligne exacte pour votre serveur, à coller dans `crontab -e`, et signale une tâche qui ne s'exécute plus.

## ⚙️ Configuration

Tout se passe dans `config.php`, qui ne contient que des valeurs littérales : écrivez celle que vous voulez, il n'y a rien d'autre à faire.

| Réglage | Défaut | Effet |
|---|---|---|
| `db` | `data/stashbin.sqlite` | Où sont stockés les secrets : un chemin pour SQLite, un tableau pour un serveur de base de données (voir plus bas) |
| `auth` | `true` | Authentification exigée pour créer et supprimer |
| `server_encryption` | `false` | Un programme peut-il envoyer un secret en clair, que le serveur chiffre (voir [API](#-api)) |
| `max_size` | `'14M'` | Taille maximale du payload chiffré, texte et fichiers compris : ceux-ci peuvent en occuper les trois quarts environ, un peu plus de 10 Mio. Un nombre d'octets, ou `'14M'`. Si `post_max_size`, dans `php.ini`, est inférieur (il vaut `8M` par défaut, environ 6 Mio de fichiers), c'est lui qui s'applique, et le formulaire l'annonce. Augmenter la limite suppose d'augmenter aussi `post_max_size` dans `php.ini` et `client_max_body_size` dans nginx, ainsi que `max_allowed_packet` avec MariaDB ou MySQL |
| `expirations` / `default_expiration` | 1 h → jamais, `1w` | Durées de vie proposées, à côté de la date et l'heure que le créateur peut choisir |
| `trust_proxy` | `false` | Si `X-Forwarded-For` et `X-Forwarded-Proto` peuvent être crus. À activer **uniquement** derrière un proxy que vous contrôlez — et à activer là, sans quoi le cookie de session perd son drapeau `Secure` et chaque accès est journalisé comme venant du proxy |
| `access_log_max` | `100` | Accès enregistrés par secret, au-delà desquels les suivants sont ignorés. Quiconque détient un lien peut faire écrire une ligne |
| `access_log_days` | `90` | Nombre de jours pendant lesquels l'adresse IP et le navigateur d'un lecteur sont conservés ; la date et l'issue restent. `null` les garde aussi longtemps que l'entrée |
| `secrets_per_page` | `50` | Entrées affichées à la fois dans l'inventaire d'un créateur |
| `login_max_failures` / `login_max_failures_account` | `10` / `50` | Échecs de connexion tolérés depuis une même adresse, et contre un même compte quelle que soit l'adresse, avant que les suivants reçoivent un `429`. Derrière un proxy, activez aussi `trust_proxy`, sinon tous les visiteurs partagent un seul compteur |
| `login_window` | `900` | Durée pendant laquelle un échec de connexion compte, en secondes |
| `invitation_hours` | `72` | Durée de validité d'un lien d'invitation ou de réinitialisation, en heures |
| `mail_from` | vide | Adresse d'expédition des invitations (`STASHBIN_MAIL_FROM`). Vide, aucun email n'est envoyé et les liens se copient à la main |
| `default_locale` | `en` | Langue servie quand celle du navigateur n'est pas traduite |
| `session_name` | `stashbin` | Nom du cookie de session, et début de celui des autres (`stashbin_lang`, `stashbin_theme`…) |

Certains acceptent en plus une variable d'environnement, indispensable en conteneur où le fichier est monté en lecture seule : `STASHBIN_DB` pour le chemin de la base, `STASHBIN_AUTH` pour l'authentification, `STASHBIN_SERVER_ENCRYPTION` pour le chiffrement par le serveur, `STASHBIN_TRUST_PROXY` pour le proxy, `STASHBIN_LOCALE` pour la langue de repli, `STASHBIN_MAX_SIZE` pour la limite de taille, et `STASHBIN_DB_DRIVER`, `_HOST`, `_PORT`, `_NAME`, `_USER`, `_PASS`, `_SOCKET`, `_CHARSET` et `STASHBIN_LDAP_URI`, `_TYPE`, `_STARTTLS`, `_CA`, `_BASE`, `_BIND_DN`, `_BIND_PASS`, `_GROUP`, `_ADMIN_GROUP`, et `STASHBIN_SSO_ISSUER`, `_CLIENT_ID`, `_CLIENT_SECRET`, `_LABEL`, `_GROUP`, `_ADMIN_GROUP`, `_GROUPS_CLAIM`, `_NAME`, `_CA` pour les connexions ci-dessous. La variable l'emporte sur le fichier quand elle est définie et non vide ; absente, elle ne change rien.

### Base de données

SQLite est le choix par défaut et ne demande rien : un fichier, un répertoire où PHP peut écrire, et le schéma est créé à la première utilisation.

Pour stocker les secrets dans **MariaDB**, **MySQL** ou **PostgreSQL**, donnez à `db` un tableau plutôt qu'un chemin :

```php
'db' => [
    'driver' => 'mariadb',     // « mariadb », « mysql » ou « postgresql »
    'host'   => '127.0.0.1',   // ou 'socket' => '/run/mysqld/mysqld.sock'
    'port'   => 3306,          // 5432 pour PostgreSQL
    'name'   => 'stashbin',
    'user'   => 'stashbin',
    'pass'   => '…',
],
```

Créez au préalable la base et un compte autorisé à y écrire : StashBin crée ses tables, jamais une base de données, ce qui demande un privilège qu'une application n'a pas à détenir. Sous MariaDB ou MySQL :

```sql
CREATE DATABASE stashbin CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER 'stashbin'@'localhost' IDENTIFIED BY '…';
GRANT ALL PRIVILEGES ON stashbin.* TO 'stashbin'@'localhost';
```

La collation binaire n'est pas un détail : les identifiants sont sensibles à la casse, et sous une collation qui l'ignore deux secrets distincts cesseraient de se distinguer. StashBin crée ses tables ainsi quelle que soit la valeur par défaut de la base, et le réglage ci-dessus évite la question.

Sous PostgreSQL :

```sql
CREATE ROLE stashbin LOGIN PASSWORD '…';
CREATE DATABASE stashbin OWNER stashbin ENCODING 'UTF8' TEMPLATE template0;
```

Un socket s'y désigne par son répertoire : `'socket' => '/var/run/postgresql'`. Rien ne transfère les secrets d'un moteur à l'autre : choisissez avant le premier.

Rien d'autre ne change : le payload reste opaque au serveur, la clé ne quitte toujours pas le navigateur, et les mêmes suites de test sont jouées contre chaque moteur.

### Annuaire d'entreprise

Chacun peut se connecter avec le mot de passe qu'il a déjà dans **Active Directory** ou un autre serveur **LDAP**. Il faut l'extension `ldap` de PHP et un réglage :

```php
'ldap' => [
    'type'        => 'ad',     // Active Directory ; 'ldap' pour tout autre
    'uri'         => 'ldaps://dc1.example.org ldaps://dc2.example.org',
    'ca'          => '/etc/ssl/certs/company-ca.pem',
    'base'        => 'DC=example,DC=org',
    'bind_dn'     => 'CN=stashbin,OU=Services,DC=example,DC=org',
    'bind_pass'   => '…',
    'group'       => 'CN=StashBin,OU=Groups,DC=example,DC=org',
    'admin_group' => 'CN=StashBin admins,OU=Groups,DC=example,DC=org',
],
```

- **Les comptes s'ouvrent d'eux-mêmes** à la première connexion, pour les membres de `group` — ou pour tout l'annuaire sans ce réglage. Le mot de passe est vérifié par l'annuaire et jamais enregistré ici. Les secrets sont chiffrés dans le navigateur comme toujours : l'annuaire dit qui peut en créer, pas ce qu'ils contiennent.
- **`admin_group` désigne les administrateurs.** Sans lui, on les nomme depuis la page des utilisateurs. Dans Active Directory, les groupes imbriqués comptent ; le groupe *principal* d'un compte (« Utilisateurs du domaine » le plus souvent) ne compte pas.
- **Partir ferme tout.** L'annuaire est réinterrogé toutes les 15 minutes (`recheck`) sur quiconque utilise une session ou un token d'API. Une personne supprimée, désactivée ou retirée du groupe perd les deux. Si l'annuaire ne répond pas, sa dernière réponse vaut un jour (`grace`).
- **La connexion doit être chiffrée**, et le certificat valide : `ldaps://`, ou `ldap://` avec `'starttls' => true`. `ca` ne sert que si la machine ne connaît pas déjà l'autorité.
- **`bind_dn` est un compte qui peut lire l'annuaire**, et ne devrait rien pouvoir faire d'autre. Il doit voir les personnes, leurs groupes et si elles sont désactivées.
- **`max_failures` (4)** mots de passe erronés pour une personne pendant `login_window`, et StashBin cesse de demander. Restez en dessous de ce qui verrouille un compte dans votre annuaire, sinon un inconnu pourrait empêcher les gens d'ouvrir leur ordinateur.
- **Gardez un administrateur créé ici** : il entre quand l'annuaire est en panne. Un compte créé ici n'est jamais ouvert par son homonyme de l'annuaire.

`php bin/directory.php` dit si le réglage fonctionne et sinon pourquoi ; `php bin/directory.php alice`, ce que l'annuaire dit de quelqu'un. Pour confier un compte existant à l'annuaire avec ses secrets, `php bin/user.php link alice` ; `unlink` le reprend.

`filter`, `login`, `name`, `id` et `stamp` s'ajoutent pour un annuaire qui nomme les choses à sa façon : `src/ldap.php` les énumère. Hors d'Active Directory, un compte désactivé n'a pas de définition commune : donnez un `filter` qui l'écarte, comme `(&(objectClass=person)(!(nsAccountLock=TRUE)))`. Un changement de mot de passe ferme les sessions ouvertes auparavant si l'annuaire le date (`pwdLastSet`, ou `pwdChangedTime` avec *ppolicy* d'OpenLDAP).

Les tests tournent contre OpenLDAP et contre Samba en Active Directory, pas contre Windows Server.

### Connexion unique

Chacun peut aussi se connecter sur la page de l'entreprise, avec ce qu'elle exige, comme un second facteur. Tout fournisseur **OpenID Connect** convient : Microsoft Entra ID, Google Workspace, Okta, Keycloak… Il faut l'extension `curl` de PHP et un réglage :

```php
'sso' => [
    'issuer'        => 'https://login.microsoftonline.com/<id du locataire>/v2.0',
    'client_id'     => '…',
    'client_secret' => '…',
    'label'         => 'Microsoft',     // le bouton : « Se connecter avec Microsoft »
    'group'         => '…',
    'admin_group'   => '…',
],
```

Chez le fournisseur, déclarez StashBin comme **application web** avec l'adresse de retour `https://<votre site>/sso.php`.

- **Les comptes s'ouvrent d'eux-mêmes** à la première connexion, pour les membres de `group` — ou pour tous ceux que le fournisseur laisse passer sans ce réglage. StashBin ne voit aucun mot de passe.
- **Les groupes doivent figurer dans le jeton d'identité**, sous le nom donné par `groups_claim` (`groups`). Entra ID donne des identifiants d'objet et non des noms, et cesse de les énumérer au-delà de 200 : déclarez-y des *rôles d'application* et posez `'groups_claim' => 'roles'`. Okta peut demander `'scope' => 'openid profile email groups'`.
- **Google ne donne pas de groupes, et son `issuer` est commun à tous les comptes Google.** Pour laisser entrer votre entreprise et personne d'autre, posez `'groups_claim' => 'hd', 'group' => 'exemple.com'`, avec votre domaine Workspace.
- **Partir ferme tout.** Le fournisseur est réinterrogé toutes les 15 minutes (`recheck`) sur quiconque utilise une session ou un token d'API. Une personne retirée du groupe perd les deux. Quand le fournisseur dit seulement que l'accès a pris fin, les sessions se ferment et les tokens d'API s'arrêtent jusqu'à la prochaine connexion. S'il ne répond pas, sa dernière réponse vaut un jour (`grace`).
- **Cela repose sur l'accès hors ligne** (`offline_access`), demandé quand le fournisseur l'annonce. Sans lui, ou avec `'offline' => false`, il faut parfois se reconnecter chaque jour, et un token d'API s'arrête un jour après la dernière connexion de son propriétaire.
- **`issuer` doit être l'adresse propre à votre entreprise.** Une adresse commune à tous, comme `common` chez Entra ID, est refusée : elle laisserait entrer n'importe qui.
- **Gardez un administrateur créé ici** : il entre quand le fournisseur est en panne.
- **Les comptes existants ne sont pas repris.** Qui porte le même nom qu'un compte déjà présent en reçoit un nouveau, avec une marque après le nom. Les programmes utilisent un [token d'API](#-api), pas un mot de passe.

Chacun porte le nom donné par `preferred_username`, ou à défaut son adresse email ; `'name'` désigne une autre information. Un lien émis par un administrateur venu du fournisseur cesse de fonctionner quand il part.

`php bin/sso.php` dit si le réglage fonctionne et sinon pourquoi. Se déconnecter de StashBin ne déconnecte pas du fournisseur.

Les tests tournent contre Keycloak, pas contre Entra ID, Google ni Okta. SAML n'est pas pris en charge.

### Langue de l'interface

L'interface est servie dans la langue du visiteur, déduite de l'en-tête `Accept-Language` qu'envoie son navigateur. Une étiquette régionale retombe sur sa langue — `fr-CA` est servi en `fr`.

**Quand aucune des langues demandées n'est traduite, c'est l'anglais qui est servi** (`default_locale`), comme le plus largement lu. Un visiteur hispanophone obtient donc l'interface anglaise, jamais une page à moitié traduite.

Un menu en haut de chaque page permet d'en changer. Il disparaît tant que recharger la page ferait perdre quelque chose : un secret en cours de saisie, un secret lisible une seule fois, un lien affiché une seule fois. Il s'appuie sur le paramètre `?lang=`, qui force la langue d'une page, quel que soit le navigateur :

```
https://exemple.org/index.php?lang=en
```

Le choix est gardé un an dans un cookie de ce navigateur (`stashbin_lang`, qui ne contient que la langue), et rien n'est enregistré sur le serveur. Il est aussi reconduit sur les liens que l'application fabrique elle-même, pour les navigateurs qui refusent les cookies.

**Ajouter une langue** — déposez un fichier dans `src/lang/`, nommé d'après son étiquette (`de.php`, `pt-br.php`), qui retourne le même tableau de clés que `src/lang/fr.php`. Rien d'autre : le code découvre les langues offertes en listant ce dossier, et le menu suit, en montrant chacune sous le nom que son fichier donne dans `language.name`. Une traduction incomplète est acceptée, les clés manquantes étant empruntées à une autre langue plutôt qu'affichées sous forme d'identifiants.

Deux rôles à ne pas confondre :

- **`default_locale` (`en`) est la langue *servie*** quand la négociation ne trouve rien.
- **`src/lang/fr.php` est la langue de *référence*** : ce qui manque à une traduction partielle est pris dans `default_locale`, et ici en dernier recours. StashBin est écrit en français, ses chaînes y naissent, et les autres langues les traduisent. Toute clé employée dans le code doit donc y figurer.

Un test unitaire vérifie que chaque langue offerte traduit intégralement la référence et que ses marqueurs `{ainsi}` correspondent.

### Clair et sombre

L'interface suit le système. Le menu au cercle à moitié plein, en haut de chaque page, impose le clair ou le sombre, ou rétablit l'automatique. Les couleurs changent sur place : un secret en cours de saisie n'est pas perdu. Sans JavaScript, la page se recharge, et le menu disparaît là où cela ferait perdre quelque chose.

Le choix est gardé un an dans un cookie de ce navigateur (`stashbin_theme`, qui ne contient que le thème), et rien n'est enregistré sur le serveur. Revenir à l'automatique supprime le cookie.

### Instance ouverte, sans authentification

```php
'auth' => false,        // dans config.php
```

```bash
STASHBIN_AUTH=0 …                     # ou par l'environnement
AUTH=0 ./containers/stashbin.sh up    # ou sur le banc d'essai
```

La création et la suppression deviennent alors accessibles à tout visiteur : plus de comptes, plus de page de connexion, `login.php` renvoie vers la page de création et le lien de suppression n'exige plus que son jeton.

> **⚠️ Ne le faites que si l'accès à l'instance est déjà restreint autrement** — réseau interne, VPN, proxy authentifiant. Sur l'Internet public, c'est un dépôt de secrets ouvert à l'écriture par n'importe qui.

Tout le reste est inchangé : le chiffrement se fait toujours dans le navigateur, le serveur ne lit toujours rien, le jeton de suppression reste stocké haché, la protection CSRF et les en-têtes de durcissement restent en place. Ces garanties sont vérifiées séparément sur une instance ouverte par la suite `tests/noauth.test.php`.

## 🔌 API

Un script peut créer des secrets avec un token. Il ne peut rien faire d'autre : ni suppression, ni liste, ni administration.

**Créez le token** depuis le menu du compte, dans **Tokens d'API** : un nom pour le reconnaître, et une date d'expiration si vous le souhaitez. Il s'affiche une seule fois, est stocké haché, et peut y être révoqué à tout moment. Donnez un token à chaque script. Il s'envoie en `Authorization: Bearer` ([RFC 6750](https://www.rfc-editor.org/rfc/rfc6750)), et les secrets qu'il crée apparaissent dans votre liste. Changer de mot de passe ne révoque pas vos tokens ; un administrateur qui désactive le compte les supprime.

Le token dit qui vous êtes, il ne chiffre rien. **Le secret doit être chiffré avant d'être envoyé**, ce que font les clients fournis. Choisissez selon ce que la machine possède :

| Sur la machine | Utilisez | Qui chiffre |
|---|---|---|
| Linux ou macOS, avec Python | [`clients/stash.py`](clients/stash.py) | votre machine |
| Windows | [`clients/stash.ps1`](clients/stash.ps1) | votre machine |
| PHP | [`clients/stash.php`](clients/stash.php) | votre machine |
| Rien d'autre que `curl` | [l'API directement](#avec-curl-seul) | le serveur, si vous l'autorisez |

L'identifiant et le mot de passe d'un compte fonctionnent aussi (`curl -u`, HTTP Basic), mais ils ouvrent tout ce que ce compte peut faire : préférez un token.

### Avec un client fourni

Chacun est un fichier unique, à copier là où il sert. Il chiffre le secret, l'envoie et affiche le lien ; le serveur ne voit jamais ni le texte, ni les fichiers, ni la clé.

**Linux et macOS**, avec Python ≥ 3.8. Sous Linux, il n'y a rien à installer : le script utilise la bibliothèque OpenSSL du système. Sous macOS, ou si le script le demande, ajoutez le paquet `cryptography` (`python3 -m pip install cryptography`, `apt install python3-cryptography` ou `dnf install python3-cryptography`) :

```bash
export STASHBIN_URL=https://stash.example.com STASHBIN_TOKEN=stash_…
python3 stash.py --expire=1d --burn          # demande le secret, qui ne s'affiche pas
printf %s "$password" | python3 stash.py --expire=1d --burn
# https://stash.example.com/view.php?id=…#…
```

**Windows**, avec le PowerShell livré avec lui (5.1) ou PowerShell 7. La première ligne autorise les scripts dans cette fenêtre, et nulle part ailleurs :

```powershell
Set-ExecutionPolicy -Scope Process Bypass
$env:STASHBIN_URL = 'https://stash.example.com'; $env:STASHBIN_TOKEN = 'stash_…'
.\stash.ps1 -Expire 1d -Burn                 # demande le secret, qui ne s'affiche pas
$password | .\stash.ps1 -Expire 1d -Burn
```

**PHP** ≥ 8.1 avec `openssl` : `php stash.php`, avec les mêmes options que `stash.py`. Sans tube, il demande lui aussi le secret, mais la saisie est visible.

| `stash.py`, `stash.php` | `stash.ps1` | |
|---|---|---|
| `--expire=1d` | `-Expire 1d` | `1h`, `1d`, `1w`, `1m`, `never`, ou une date avec son heure et son fuseau : `2027-01-31T18:00+01:00` |
| `--burn` | `-Burn` | Détruit dès sa lecture |
| `--reads=3` | `-Reads 3` | Détruit à la troisième lecture, jusqu'à 100 |
| `--file=a.pdf --file=b.pem` | `-File a.pdf, b.pem` | Joint des fichiers, jusqu'à 50 ; il peut alors n'y avoir aucun texte (`< /dev/null` dans un script) |
| `--json` | `-Json` | Affiche aussi le lien de suppression |
| `--encrypt` | `-Encrypt` | [Chiffre sans envoyer](#en-chiffrant-soi-même) |
| `--help` | `-Help` | Rappelle tout cela |

Lancé depuis un autre programme (`powershell -File stash.ps1 …`), `stash.ps1` ne prend qu'un seul fichier.

La variable `STASHBIN_SECRET_PASS` pose un mot de passe que le lecteur devra saisir.

Dans un terminal, le lien s'accompagne de son **QR code**, à scanner avec un téléphone. Un script qui récupère la sortie (`lien=$(python3 stash.py …)`) ne reçoit que le lien.

### Avec curl seul

Ici, le texte part tel quel, en HTTPS, et **le serveur le voit passer**. C'est refusé (`encryption_disabled`) tant que vous ne l'autorisez pas par `'server_encryption' => true` dans `config.php`.

```bash
export STASHBIN_TOKEN=stash_…

curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @- <<'JSON'
{"secret": "le texte à partager", "expire": "1d", "burn": true}
JSON
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1,"link":"https://stash.example.com/view.php?id=…#…"}
```

Écrit ainsi, en bash ou en zsh, ni le token ni le secret n'apparaissent dans la liste des commandes en cours, que tout utilisateur de la machine peut lire.

| Champ | Valeur |
|---|---|
| `secret` | Le texte à partager, obligatoire |
| `expire` | `1h`, `1d`, `1w`, `1m` ou `never`, selon `expirations` ; `default_expiration` s'il est omis. Ou `custom`, avec `expires_at` |
| `expires_at` | L'instant de l'expiration, un horodatage Unix (`date -d '2027-01-31 18:00' +%s`), seulement avec `"expire": "custom"` |
| `burn` | `true` pour le détruire dès sa lecture, `false` s'il est omis |
| `max_reads` | Combien de fois il peut être lu avant d'être détruit, de 1 à 100 ; sans limite s'il est omis. `1` équivaut à `burn` |
| `password` | Celui que le lecteur devra saisir, aucun s'il est omis |

La réponse est un `201`, et `link` est le lien à envoyer. `expires` (un horodatage Unix) et `max_reads` disent ce qui a été compris, `null` signifiant sans limite. Un champ absent de ce tableau est refusé en étant nommé (`unknown_field`), pour qu'une faute de frappe ne laisse jamais un secret moins protégé que demandé. Créer se fait toujours en `POST` : `curl` s'en charge dès qu'il y a un `-d`, les autres outils doivent le préciser. Un `GET` lit un secret, et répond `invalid_id` si aucun n'est indiqué.

Le serveur chiffre aussitôt le secret et n'en garde aucune trace : ni le texte ni la clé ne s'écrivent dans la base, un journal ou un fichier. Mais qui contrôle le serveur pourrait le lire au passage, ce qui n'est vrai d'aucun autre secret. La requête est limitée à 8 Kio : plus grosse, elle est refusée, mais PHP a pu la mettre dans un fichier temporaire, effacé aussitôt. Derrière un proxy, `link` n'est juste que si le proxy transmet l'en-tête `Host`. Les fichiers joints ne passent pas par là : utilisez un client. Pour envoyer le texte contenu dans un fichier : `jq -Rs '{secret: .}' fichier | curl … -d @-`.

### En chiffrant soi-même

Pour que le serveur ne voie rien, chiffrez d'abord et laissez `curl` envoyer le résultat. Aucun réglage n'est nécessaire :

```bash
# 1. Chiffrer, sur votre machine : la requête va dans secret.json, la clé dans key.txt
printf %s "$secret" | python3 stash.py --encrypt --expire=1d --burn > secret.json 2> key.txt

# 2. Envoyer
curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @secret.json
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1}

# 3. Le lien : l'« id » reçu, puis la clé, qui n'est jamais partie
echo "https://stash.example.com/view.php?id=ID#$(cat key.txt)"
```

Voici la requête la plus simple que puisse produire un client, dans n'importe quel langage. Les clients écrivent le format qui peut porter des fichiers, décrit plus bas (`"v": 3`), qu'il y en ait ou non, pour que le serveur ne puisse pas le savoir :

```json
{
  "payload": { "v": 1, "iv": "…", "salt": "…", "iter": 600000, "pwd": 0, "ct": "…" },
  "expire": "1d",
  "burn": true
}
```

- `K` fait 32 octets aléatoires, `salt` 16, `iv` 12. Tous, ainsi que `ct`, s'écrivent en base64url sans remplissage.
- La clé AES est le PBKDF2-SHA256 de `K` suivi du mot de passe s'il y en a un, sur `salt`, `iter` fois, pour 32 octets. `pwd` vaut `1` quand il y a un mot de passe.
- `ct` est le texte UTF-8 chiffré en AES-256-GCM, son étiquette de 16 octets à la fin.
- `expire` est l'une des valeurs ci-dessus, ou `custom` avec `expires_at`, un horodatage Unix. `expire`, `burn` et `max_reads` peuvent être omis. `password` ne va pas avec un payload : il est refusé.
- `idempotency_key`, facultatif, permet de renvoyer la requête sans risque quand sa réponse s'est perdue : 22 à 64 caractères en base64url, tirés au hasard pour chaque secret (16 octets suffisent). La même clé avec le même payload redonne la première réponse au lieu de créer un second secret. Gardez-la pour vous, comme le jeton de suppression, qui s'en déduit. Nos pages et les clients en envoient une et essaient deux fois d'eux-mêmes ; comme `--encrypt` en écrit une aussi, `curl --retry 3 --retry-all-errors` est sans risque avec `secret.json`. Elle ne va pas avec `secret`.
- Avec `"v": 3`, qu'écrivent nos propres pages et les clients, des fichiers peuvent accompagner le texte. Ce qui est chiffré est alors : quatre octets pour la longueur d'un en-tête, gros-boutiste, l'en-tête, `{"text": "…", "files": [{"name": "rapport.pdf", "size": 1234}]}` en JSON UTF-8, puis les octets des fichiers à la suite ; sans fichier, `files` est vide. `stashbin:3` est donné à AES-GCM comme donnée additionnelle. Le payload contient ces six champs et aucun autre, `iv` en exactement 16 caractères et `salt` en 22. Les secrets créés auparavant peuvent avoir `"v": 2` : un fichier au plus, un en-tête `{"text": "…", "name": "rapport.pdf"}` sans `name` s'il n'y en a pas, et `stashbin:2`.
- Un programme qui lit demande `api.php?id=ID&v=3`. Sans lui, un secret à ce format répond `409` et reste intact, pour qu'un programme incapable de le lire ne le consomme pas.
- La réponse est un `201` avec `id` et `delete_token`. Le lien est `view.php?id=ID#K` : **`K` ne va jamais au serveur**.

[`tests/vector.json`](tests/vector.json) est un exemple complet pour vérifier un client, et [`tests/vector-files.json`](tests/vector-files.json) un autre avec des fichiers. Une erreur est un objet JSON dont `error` s'adresse aux humains, et dont `code` ne change jamais :

| Statut | `code` | Signification |
|---|---|---|
| 400 | `bad_request`, `bad_payload`, `incomplete_payload` | Un champ manque ou n'est pas du bon type |
| 400 | `unknown_field` | Un champ que l'API ne connaît pas, nommé dans `error` |
| 400 | `bad_reads` | `max_reads` n'est pas un entier de 1 à 100, ou contredit `burn` |
| 400 | `unknown_expiration`, `bad_expiry` | `expire` n'est pas proposé, ou `expires_at` est passé, ou envoyé sans `"expire": "custom"` |
| 401 | `bad_token` | Token inconnu, expiré ou révoqué |
| 401 | `bad_credentials`, `unauthorized` | Mauvais identifiant ou mot de passe ; rien n'a été envoyé |
| 403 | `encryption_disabled` | `secret` a été envoyé, et `server_encryption` est désactivé |
| 403 | `https_required` | L'appel a été fait en HTTP simple |
| 404 | `not_found` | En lecture seulement : ce secret n'a jamais existé, ou n'est plus là |
| 409 | `key_reused` | Cette `idempotency_key` a déjà servi avec un autre contenu ou un autre nombre de lectures, ou pour un secret qui n'existe plus |
| 409 | `outdated_page` | En lecture seulement : ce secret se demande avec le `v` de son format, ou un plus grand |
| 413 | `too_large` | Au-delà de `max_size`, ou de 8 Kio avec `secret` |
| 415 | `json_expected` | Il manque `Content-Type: application/json` |
| 429 | `throttled` | Trop d'échecs de connexion, ou plusieurs appels à la fois avec un identifiant et un mot de passe. Les tokens n'ont pas cette limite |
| 503 | `directory_down` | Avec un identifiant et un mot de passe seulement : l'annuaire de l'entreprise ne répond pas |

Sous Apache avec PHP-FPM, ajoutez `CGIPassAuth On` au bloc `<Directory>`, sinon PHP ne voit jamais le token et répond `unauthorized`. Sur une instance ouverte, n'importe quels identifiants conviennent, mais il faut en envoyer.

## 🗂 Structure

```
config.php          réglages (authentification, expirations, taille max,
                    chemin de la base, langue de repli)
containers/         banc d'essai multi-versions (voir containers/README.md)
├── stashbin.sh     pilote unique : up, user, logs, down, reset, clean,
│                   list, test
├── Containerfile.apache    Apache + mod_php
├── Containerfile.nginx     nginx + PHP-FPM
├── nginx.conf              configuration du serveur nginx
└── *-entrypoint.sh         démarrage des deux piles
public/             document root : pages, API, assets
├── index.php       création de secret (authentifié)
├── view.php        lecture publique
├── api.php         API JSON (création, lecture)
├── delete.php      page de confirmation derrière le lien de suppression
├── secrets.php     inventaire du créateur : états et journal des accès
├── account.php     changer son propre mot de passe
├── tokens.php      créer et révoquer ses tokens d'API
├── invite.php      choisir un mot de passe par une invitation
├── admin.php       état et santé de l'instance (administrateurs)
├── users.php       comptes (administrateurs)
├── invitations.php créer un utilisateur, et les liens en attente (administrateurs)
├── login.php       connexion ; logout.php, déconnexion
├── about.php       but, version, licence, code source, installation sur téléphone
├── manifest.php    ce qu'il faut au navigateur pour l'installer comme application
└── assets/         styles, et js/ : crypto.js, puis un module par page
tests/              jeu de test complet (voir son README)
├── run.sh          lanceur unique : construit, joue, nettoie
├── unit.test.php   fonctions de src/
├── api.test.php    règles métier de l'API
├── security.test.php  garanties de sécurité
├── noauth.test.php    comportement de l'instance ouverte
├── directory.test.php  connexion avec un annuaire d'entreprise
├── sso.test.php        connexion par un fournisseur OpenID Connect
├── browser.test.mjs   cryptographie et parcours, dans un vrai navigateur
├── unit/, api/, security/, browser/   les tests de chaque suite, par sujet
├── clients/        stash.ps1 depuis une session PowerShell, sous Windows aussi
├── vector*.json    exemples complets, sur lesquels chaque client est vérifié
└── lib.php         assertions et client HTTP, sans dépendance
src/                code partagé, un fichier par domaine, chargé par bootstrap.php
├── config.php, database.php        réglages, connexion et schéma
├── request.php, response.php       ce qui entre, ce qui sort
├── session.php, credentials.php    qui est connecté ; mots de passe, invitations
├── ldap.php, directory.php         interroger un annuaire ; les comptes de ses membres
├── oidc.php, sso.php               interroger un fournisseur OpenID Connect ; s'y connecter
├── accounts.php, inventory.php     comptes ; secrets d'un créateur
├── tokens.php                      tokens d'API
├── pastes.php, maintenance.php     vie d'un secret ; purge
├── encryption.php                  chiffrer pour un programme, si c'est autorisé
├── theme.php                       clair ou sombre
├── mail.php                        envoi d'une invitation
└── health.php, html.php, i18n.php  contrôles de santé ; HTML commun ; langue
src/db/             un fichier par moteur offert (sqlite.php, mysql.php, pgsql.php)
src/lang/           un fichier par langue offerte (fr.php fait référence)
clients/            stash.py, stash.ps1 et stash.php : créent un secret depuis un
                    script ou un terminal ; chacun se suffit à lui-même
bin/user.php        gestion des comptes en CLI
bin/directory.php   dit si l'annuaire de l'entreprise est utilisable
bin/sso.php         dit si la connexion unique est utilisable
bin/purge.php       efface les secrets expirés, pour cron
data/               base SQLite (créée automatiquement ; inutilisée sur serveur)
└── .htaccess       « Require all denied » : garde-fou si le document root
                    est mal configuré et pointe sur la racine du projet
```

## 🛡 Modèle de sécurité

- Le serveur ne voit **jamais** le contenu en clair, la clé, ni le mot de passe optionnel. Une exception, désactivée par défaut : avec `server_encryption`, un programme peut lui confier un secret à chiffrer. Il n'en garde rien, mais il le voit.
- **Les fichiers joints ne sont jamais analysés contre les virus** : le serveur ne peut pas les lire, et la page le dit à qui ouvre le lien. Ils sont rangés en base comme tout secret, jamais sous forme de fichiers : rien d'eux ne peut s'exécuter sur le serveur. Côté lecteur, leurs noms sont débarrassés des dossiers, des caractères invisibles et de tout ce qui déguiserait une extension, ils ne sont proposés qu'en téléchargement, et l'avertissement est plus ferme pour les programmes et les documents à macros.
- Créer un secret exige un compte ; lire n'exige que le lien (+ mot de passe éventuel).
- Supprimer exige d'être connecté **et**, soit de posséder le jeton remis au créateur, soit d'être le propriétaire du secret. L'un ne vaut jamais l'autre : un lien de suppression qui fuit est inutilisable par un inconnu, et un inconnu connecté ne peut pas supprimer ce qui ne lui appartient pas. Ouvrir le lien de suppression ne supprime rien : il mène à une page avec un bouton, et le jeton voyage derrière le `#`, si bien que ni un aperçu de lien ni un journal d'accès ne s'en emparent.
- Ces deux dernières règles tombent — et seulement elles — si l'exploitant met `'auth' => false` : c'est un choix explicite, jamais le défaut livré.
- **Ce que le serveur sait**, et il vaut mieux le savoir : quel compte a créé quel secret, et pour chaque accès la date, l'adresse IP du lecteur telle que vue par le serveur web, et le navigateur qu'il déclare. Rien ne décrit le contenu — pas même une étiquette — et ce journal existe pour répondre à « est-ce qu'il l'a lu ? ». L'entrée vit tant que son créateur la garde, mais l'adresse et le navigateur sont effacés après `access_log_days` (90 par défaut), et la page de lecture dit au lecteur ce qui est enregistré. Une instance sans authentification n'enregistre rien de tout ça : ni propriétaire, ni journal.
- Un administrateur voit des totaux, jamais les secrets d'un autre compte ni qui les a lus, et ne peut modifier aucun réglage depuis l'interface : ils restent dans `config.php`. Il peut en revanche créer un lien de réinitialisation pour n'importe quel compte et s'en servir lui-même ; le propriétaire s'en apercevrait, son mot de passe cessant de fonctionner. Un lien cesse de fonctionner quand l'administrateur qui l'a émis est rétrogradé, désactivé ou supprimé, et la personne visée peut l'annuler.
- Un secret à usage unique est revendiqué par une écriture conditionnelle avant d'être servi, pour que des lecteurs simultanés ne puissent pas en repartir chacun avec une copie. Un secret qui autorise plusieurs lectures les décompte de la même façon : si vingt personnes en ouvrent un qui en permet trois, trois le reçoivent.
- JavaScript est nécessaire pour créer et pour lire un secret, puisque c'est là que le chiffrement a lieu, et pour suivre un lien de suppression ou d'invitation, dont le jeton est derrière le `#`. Les pages concernées le disent quand il est désactivé. La connexion, l'inventaire et l'administration fonctionnent sans. Une exception : un navigateur antérieur aux commandes de `<dialog>` (2025) a besoin du script pour promouvoir ou supprimer un compte depuis l'interface ; `bin/user.php` fait les deux.
- Un token d'API crée des secrets et n'ouvre rien d'autre. Il s'affiche une seule fois et est stocké haché ; seul son propriétaire sait qu'il existe, et désactiver le compte le supprime.
- « Rester connecté » n'agit que si on le coche. Il laisse un cookie valable 30 jours à partir de la connexion, dont le serveur ne garde qu'une empreinte. Se déconnecter l'annule ; changer le mot de passe ou désactiver le compte l'annule sur tous les navigateurs.
- Sessions `HttpOnly`/`SameSite`, jetons CSRF, CSP stricte, mots de passe hachés (`password_hash`).
- Ce que le serveur peut faire s'il est compromis : supprimer des secrets, servir du JavaScript malveillant aux futurs visiteurs. C'est la même limite que PrivateBin — l'intégrité du serveur reste importante.

## 📄 Licence

Distribué sous licence [MIT](LICENSE).

StashBin est une implémentation indépendante, écrite à partir de zéro. Le projet
[PrivateBin](https://github.com/PrivateBin/PrivateBin) (licence zlib/libpng) en a
inspiré le concept et le modèle de sécurité, mais aucun code n'en est issu : la
mention ci-dessus est un remerciement, pas une obligation de licence.
