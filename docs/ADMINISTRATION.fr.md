# Administrer StashBin

*[English](ADMINISTRATION.md) · **Français*** · [← README](../README.fr.md)

Pour qui installe une instance et s'en occupe : ses utilisateurs, ses réglages, ses liaisons avec une base de données, un annuaire d'entreprise ou une page de connexion. Installer, mettre à jour et sauvegarder sont dans [DEPLOYMENT.fr.md](../DEPLOYMENT.fr.md).

## Gestion des utilisateurs

Le premier compte se crée en ligne de commande — la page de connexion dit comment tant qu'il n'y en a aucun — et il est administrateur. Ensuite, tout se passe dans l'interface : l'**Administration** a trois onglets. **État** montre l'état de l'instance. **Utilisateurs** gère les comptes ; nommer un administrateur et supprimer un compte demandent une confirmation. La suppression dit combien de ses secrets sont encore lisibles, et les garde ou les détruit avec lui : une fois le compte parti, plus personne ne le peut. Désactiver ferme un compte sans le supprimer, sauf ses tokens d'API, qui ne reviennent pas. **Invitations** crée les comptes et remet un lien par lequel chacun choisit son propre mot de passe — il sert une fois, pendant `invitation_hours` — puis liste les liens en attente, pour les renouveler ou les annuler. Le même lien réinitialise un mot de passe oublié. Personne ne peut y agir sur son propre compte : il reste donc toujours un administrateur. Qui cesse de l'être, ou s'en va, emporte les liens qu'il a émis : la page dit pour qui en créer de nouveaux.

À la mise à jour d'une instance qui n'a qu'un compte, celui-ci devient administrateur. S'il y en a plusieurs, rien ne dit lequel l'est : désignez-le avec `promote`.

**Envoyer le lien par email** — renseignez dans `mail_from` l'adresse d'expédition. La page qui affiche un nouveau lien propose alors de l'envoyer, dans l'une des langues offertes. Les messages passent par le programme de messagerie réglé dans PHP (`sendmail_path`), souvent absent d'un conteneur : installez-y `msmtp` ou un équivalent. L'adresse du destinataire n'est pas enregistrée. Qui peut lire cette boîte peut utiliser le lien, une fois, jusqu'à son expiration. `mail_from` est ce que voit le destinataire ; les messages qui n'ont pas pu être remis reviennent à l'expéditeur annoncé par le programme de messagerie, qui se règle chez lui (`from` dans `msmtp`, ou `-f` dans `sendmail_path`), et certains serveurs refusent un message quand les deux ne concordent pas.

**Une connexion** dure deux heures sans visite et un jour au plus, ou 30 jours pour qui coche « Rester connecté ».

**Le journal du serveur dit qui a fait quoi** : chaque action sur un compte, avec l'administrateur qui l'a faite, chaque connexion refusée et chaque adresse écartée. Les lignes commencent par `StashBin:`, dans le journal où PHP écrit ses erreurs. Un nom qui n'est celui d'aucun compte n'y figure pas, parce qu'on y tape parfois son mot de passe ; rien n'y est jamais dit d'un secret.

La ligne de commande fait la même chose, et sert de recours quand plus personne ne peut administrer l'instance :

```bash
php bin/user.php add <nom>      # créer un compte
php bin/user.php passwd <nom>   # changer le mot de passe
php bin/user.php del <nom>      # supprimer ; --delete-secrets ou --keep-secrets s'il en reste de lisibles
php bin/user.php promote <nom>  # le nommer administrateur (l'inverse : demote)
php bin/user.php disable <nom>  # le fermer, en ne perdant que ses tokens d'API (l'inverse : enable)
php bin/user.php list           # lister
php bin/user.php space          # la place que prennent les secrets de chaque compte
```

En conteneur, les mêmes sous-commandes passent par le script du banc d'essai, qui les exécute sous l'identité `www-data` :

```bash
./containers/stashbin.sh user add alice
./containers/stashbin.sh user passwd alice
./containers/stashbin.sh user del alice
./containers/stashbin.sh user list
```

> L'identité compte : un compte créé en `root` rendrait la base inaccessible en écriture au serveur web, et la panne n'apparaîtrait qu'au moment de créer un secret — pas à la connexion. Avec SQLite, ces commandes refusent de s'exécuter en `root` et donnent la ligne à taper à la place.

## Purge

Personne ne peut lire un secret après son expiration, mais son chiffré n'est effacé que lorsque quelqu'un se sert de l'instance. Il en va de même d'un secret à usage unique dont le lecteur n'a jamais dit qu'il était arrivé, dix minutes après son ouverture. Si elle est peu fréquentée, ajoutez une tâche cron, sous l'identité du serveur web, par exemple dans `/etc/cron.d/stashbin` :

```cron
*/15 * * * *  www-data  php /var/www/StashBin/bin/purge.php >/dev/null
```

La page d'administration donne la ligne exacte pour votre serveur, à coller dans `crontab -e`, et signale une tâche qui ne s'exécute plus.

**Quand l'horloge du serveur saute de plus de trois jours**, rien de ce qui a expiré n'est effacé pendant un jour : une horloge mal réglée pendant une heure détruisait des secrets encore valables. Ils restent illisibles en attendant. **État** le dit, et **Purger maintenant** confirme que l'heure est juste. Un site que personne n'a visité pendant trois jours, sans tâche cron, affiche le même message.

**Quand le disque d'une base SQLite se remplit**, la création de secrets est refusée (`507`) tant qu'il reste encore la place de trois des plus gros : se connecter, lire et supprimer écrivent aussi, et s'arrêteraient sinon tous ensemble. **État** montre ce qu'il reste, et `php bin/user.php space` quels comptes en prennent le plus. Supprimer des secrets rend leur place au fichier, qui la réutilise ; il ne rétrécit pas.

## Ce qui est gardé, et combien de temps

Une adresse IP est une donnée personnelle dans beaucoup de pays, et ceux qui ouvrent un lien sont souvent extérieurs à l'entreprise. Voici de quoi répondre si quelqu'un le demande.

| Quoi | Jusqu'à quand |
|---|---|
| Le chiffré d'un secret | Sa destruction, sa suppression ou son expiration, puis au plus tard la purge suivante |
| Ses dates, sa taille, la présence d'un mot de passe, et son propriétaire | Le retrait de l'entrée par son propriétaire |
| Qui l'a ouvert : date, adresse IP, navigateur | L'adresse et le navigateur partent après `access_log_days` (90 jours), la date avec l'entrée. `access_log_max` à `0` n'en enregistre rien |
| **Le journal de votre serveur web** : adresse, navigateur, page et identifiant du secret, jamais sa clé | À vous de voir : 14 jours sous Debian, par `/etc/logrotate.d/`. StashBin ne peut pas le raccourcir |
| Les comptes : nom, création, dernière connexion, mot de passe haché | La suppression du compte |
| Les tokens d'API : leur nom, leur dernier usage, un haché | Leur révocation |
| Les connexions ratées : des hachés du nom et de l'adresse | Un quart d'heure environ, puis l'essai suivant les efface |
| « Rester connecté » : un haché | 30 jours, ou la déconnexion |
| Avec la connexion unique, un jeton pour interroger de nouveau le fournisseur, chiffré | La fin de l'accès |
| Le journal de PHP : qui a fait quoi sur un compte, et pourquoi quelqu'un a été refusé | Selon votre serveur |
| Vos [sauvegardes](../DEPLOYMENT.fr.md#sauvegarder) : toute la base | Leur suppression : ce qui a été effacé depuis s'y trouve encore |

Pour que le serveur web ne garde pas non plus de journal des lecteurs, dans la configuration du site : `access_log off;` avec nginx, `CustomLog /dev/null combined` avec Apache. Vous ne verrez alors plus qui a tenté quoi, le jour où ça compte.

## Configuration

Tout se passe dans `config.php`, qui ne contient que des valeurs littérales : écrivez celle que vous voulez, il n'y a rien d'autre à faire.

| Réglage | Défaut | Effet |
|---|---|---|
| `db` | `data/stashbin.sqlite` | Où sont stockés les secrets : un chemin pour SQLite, un tableau pour un serveur de base de données (voir plus bas) |
| `auth` | `true` | Authentification exigée pour créer et supprimer |
| `api` | `false` | Des programmes peuvent-ils créer des secrets, avec un token ou un compte (voir [API](API.fr.md)). Ce réglage arrête les programmes qui se présentent comme tels : quelqu'un qui a un compte peut toujours automatiser les pages du site, comme sur n'importe quel site |
| `server_encryption` | `false` | Avec `api`, un programme peut-il envoyer un secret en clair, que le serveur chiffre (voir [API](API.fr.md)) |
| `max_size` | `'14M'` | Taille maximale du payload chiffré, texte et fichiers compris : ceux-ci peuvent en occuper les trois quarts environ, un peu plus de 10 Mio. Un nombre d'octets, `'14M'` ou `'14 MB'`. Si `post_max_size`, dans `php.ini`, est inférieur (il vaut `8M` par défaut, environ 6 Mio de fichiers), c'est lui qui s'applique, et le formulaire l'annonce. Augmenter la limite suppose d'augmenter aussi `post_max_size` dans `php.ini` et `client_max_body_size` dans nginx, `memory_limit` dans `php.ini` à cinq fois autant, ainsi que `max_allowed_packet` avec MariaDB ou MySQL |
| `expirations` / `default_expiration` | 1 h → 30 jours, `1w` | Durées de vie proposées, à côté de la date et l'heure que le créateur peut choisir. `'never' => null` en ajoute une sans fin : un tel secret reste lisible jusqu'à ce que quelqu'un le supprime |
| `default_reads` | `1` | Combien de fois un secret peut être lu, tel que le formulaire le propose au départ ; `null` pour ne pas mettre de limite. Son auteur peut le changer. Les programmes ne sont pas concernés : ils disent ce qu'ils veulent |
| `max_lifetime` / `max_reads` | `null` / `null` | [Règles](#règles-des-nouveaux-secrets) que tout nouveau secret doit suivre |
| `trust_proxy` | `false` | Si `X-Forwarded-For` et `X-Forwarded-Proto` peuvent être crus. À activer **uniquement** derrière un proxy que vous contrôlez — et à activer là, sans quoi le cookie de session perd son drapeau `Secure` et chaque accès est journalisé comme venant du proxy. Le proxy a [ses propres lignes](../DEPLOYMENT.fr.md#derrière-un-proxy-inverse) à ajouter |
| `public_url` | vide | L'adresse qu'utilisent les visiteurs, comme `https://example.org/stash/`. Vide, elle est lue dans chaque demande. Utile seulement derrière un proxy qui ajoute un dossier ou ne transmet pas le nom : les liens que le serveur écrit lui-même, pour un programme ou la connexion unique, ne mèneraient nulle part |
| `access_log_max` | `100` | Accès enregistrés par secret, au-delà desquels les suivants sont ignorés. Quiconque détient un lien peut faire écrire une ligne. `0` n'enregistre rien |
| `access_log_days` | `90` | Nombre de jours pendant lesquels l'adresse IP et le navigateur d'un lecteur sont conservés ; la date et l'issue restent. `null` les garde aussi longtemps que l'entrée |
| `secrets_per_page` | `50` | Entrées affichées à la fois dans l'inventaire d'un créateur |
| `login_max_failures` | `10` | Échecs de connexion tolérés sur un même compte depuis une même adresse, avant que les suivants reçoivent un `429`. Un nouveau mot de passe remet le compteur à zéro |
| `login_max_failures_address` / `login_max_failures_account` | `50` / `50` | De même depuis une adresse, quel que soit le compte, et sur un compte, quelle que soit l'adresse. Un bureau partage souvent une seule adresse, donc un seul compteur : augmentez le premier s'il est grand. Derrière un proxy, activez aussi `trust_proxy`, sinon tous les visiteurs partagent un seul compteur |
| `login_window` | `900` | Durée pendant laquelle un échec de connexion compte, en secondes |
| `invitation_hours` | `72` | Durée de validité d'un lien d'invitation ou de réinitialisation, en heures |
| `mail_from` | vide | Adresse d'expédition des invitations (`STASHBIN_MAIL_FROM`). Vide, aucun email n'est envoyé et les liens se copient à la main |
| `default_locale` | `en` | Langue servie quand celle du navigateur n'est pas traduite |
| `session_name` | `stashbin` | Nom du cookie de session, et début de celui des autres (`stashbin_lang`, `stashbin_theme`…). En HTTPS, les deux qui ouvrent un compte commencent par `__Host-`, pour qu'un site voisin ne puisse pas les poser |

Certains acceptent en plus une variable d'environnement, indispensable en conteneur où le fichier est monté en lecture seule : `STASHBIN_DB` pour le chemin de la base, `STASHBIN_AUTH` pour l'authentification, `STASHBIN_API` pour l'API, `STASHBIN_SERVER_ENCRYPTION` pour le chiffrement par le serveur, `STASHBIN_TRUST_PROXY` pour le proxy, `STASHBIN_PUBLIC_URL` pour l'adresse du site, `STASHBIN_LOCALE` pour la langue de repli, `STASHBIN_MAX_SIZE` pour la limite de taille, `STASHBIN_MAX_LIFETIME` et `STASHBIN_MAX_READS` pour les règles, et `STASHBIN_DB_DRIVER`, `_HOST`, `_PORT`, `_NAME`, `_USER`, `_PASS`, `_SOCKET`, `_CHARSET` et `STASHBIN_LDAP_URI`, `_TYPE`, `_STARTTLS`, `_CA`, `_BASE`, `_BIND_DN`, `_BIND_PASS`, `_GROUP`, `_ADMIN_GROUP`, `_FILTER`, `_MAX_FAILURES`, `_LOCKOUT_RESET`, `_RECHECK`, `_GRACE`, et `STASHBIN_SSO_ISSUER`, `_CLIENT_ID`, `_CLIENT_SECRET`, `_LABEL`, `_GROUP`, `_ADMIN_GROUP`, `_GROUPS_CLAIM`, `_NAME`, `_CA`, `_SCOPE`, `_OFFLINE`, `_RECHECK`, `_GRACE` pour les connexions ci-dessous. La variable l'emporte sur le fichier quand elle est définie et non vide ; absente, elle ne change rien.

### Règles des nouveaux secrets

Chacun choisit la durée d'un secret et le nombre de ses lectures. Vous pouvez y mettre des limites :

```php
'max_lifetime'      => 604800,   // une semaine au plus, en secondes
'max_reads'         => 5,        // cinq lectures au plus ; 1 rend tout secret à usage unique
```

Chacune est indépendante. Le formulaire ne propose alors que ce qui est permis, et le serveur refuse le reste (`against_rules`), que la demande vienne du site ou d'un programme. Un script qui n'indique pas `max_reads` doit le faire dès qu'il y a une limite.

- **Les secrets déjà créés restent tels quels.** Pour en raccourcir un, son créateur le supprime et en fait un autre.
- **Les durées proposées** sont celles d'`expirations` qui conviennent, et `default_expiration` cède la place à la plus longue d'entre elles s'il ne convient pas. Il en faut au moins une : pour moins d'une heure, ajoutez une durée plus courte à `expirations`.
- **Un mot de passe ne peut pas être imposé** : le serveur ne le voit jamais, et devrait croire l'auteur sur parole. Chacun reste libre d'en mettre un.
- **Une valeur qui n'a pas de sens arrête la création**, plutôt que de vous laisser croire que la règle s'applique. La page d'administration (`/admin.php`) le signale, et le journal du serveur dit laquelle.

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
- **`admin_group` désigne les administrateurs.** Sans lui, on les nomme depuis la page des utilisateurs. Dans Active Directory, les groupes imbriqués comptent ; le groupe *principal* d'un compte (« Utilisateurs du domaine » le plus souvent) ne compte pas. Un groupe qui ne montre aucun membre est pris pour une erreur de réglage : personne n'entre, et personne n'est mis dehors.
- **Partir ferme tout.** L'annuaire est réinterrogé toutes les 15 minutes (`recheck`) sur quiconque utilise une session ou un token d'API. Une personne supprimée, désactivée ou retirée du groupe est déconnectée, et ses tokens d'API s'arrêtent jusqu'à son retour. La page des utilisateurs le montre. Ce qu'elle a partagé s'ouvre toujours : supprimez le compte avec ses secrets pour y mettre fin aussi. Si l'annuaire ne répond pas, sa dernière réponse vaut un jour (`grace`).
- **La connexion doit être chiffrée**, et le certificat valide : `ldaps://`, ou `ldap://` avec `'starttls' => true`. `ca` ne sert que si la machine ne connaît pas déjà l'autorité.
- **`bind_dn` est un compte qui peut lire l'annuaire**, et ne devrait rien pouvoir faire d'autre. Il doit voir les personnes, leurs groupes et si elles sont désactivées.
- **Deux nombres évitent qu'un inconnu empêche les gens d'ouvrir leur ordinateur**, si votre annuaire verrouille les comptes après quelques mots de passe erronés. `max_failures` (4) est le nombre d'erreurs que StashBin transmet pour une personne avant de cesser de demander : restez en dessous de votre seuil de verrouillage. `lockout_reset` (30) est le nombre de minutes sans échec après lequel votre annuaire recommence à compter (« Réinitialiser le compteur de verrouillages du compte après » dans Windows) : ne mettez pas moins. Qui a épuisé ses essais attend le produit des deux, deux heures par défaut. Le bon mot de passe, tapé avant, remet le compte à zéro.
- **Gardez un administrateur créé ici** : il entre quand l'annuaire est en panne. Un compte créé ici n'est jamais ouvert par son homonyme de l'annuaire : le jour où vous branchez l'annuaire, ceux qui en avaient un gardent leur ancien mot de passe jusqu'à ce que vous le confiiez (`link`, plus bas).
- **Refusé avec le bon mot de passe ?** La page ne peut pas le dire sans apprendre à un inconnu que le mot de passe est bon. Le journal du serveur, si : hors du groupe, mot de passe à changer d'abord, compte créé ici sous le même nom.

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
- **Google ne donne pas de groupes, et son `issuer` est commun à tous les comptes Google du monde.** La connexion unique reste coupée tant que vous ne dites pas qui laisser entrer : `'groups_claim' => 'hd', 'group' => 'exemple.com'`, avec votre domaine Workspace.
- **Partir ferme tout.** Le fournisseur est réinterrogé toutes les 15 minutes (`recheck`) sur quiconque utilise une session ou un token d'API. Une personne retirée du groupe, ou désactivée là-bas, est déconnectée, et ses tokens d'API s'arrêtent jusqu'à son retour. Ce qu'elle a partagé s'ouvre toujours. S'il ne répond pas, sa dernière réponse vaut un jour (`grace`).
- **Cela repose sur l'accès hors ligne** (`offline_access`), demandé quand le fournisseur l'annonce, et à sa manière chez Google. Sans lui, ou avec `'offline' => false`, il faut parfois se reconnecter chaque jour, et un token d'API s'arrête un jour après la dernière connexion de son propriétaire.
- **`issuer` doit être l'adresse propre à votre entreprise.** Une adresse commune à tous, comme `common` chez Entra ID, est refusée : elle laisserait entrer n'importe qui.
- **Gardez un administrateur créé ici** : il entre quand le fournisseur est en panne.
- **Les comptes existants ne sont pas repris d'eux-mêmes.** Qui porte le même nom qu'un compte déjà présent en reçoit un nouveau, avec une marque après le nom. Pour lui rendre l'ancien, avec les secrets et les tokens des deux, faites-le se connecter une fois, puis `php bin/user.php link alice alice~3f2a1b`. Les programmes utilisent un [token d'API](API.fr.md), pas un mot de passe.

Chacun porte le nom donné par `preferred_username`, ou à défaut son adresse email ; `'name'` désigne une autre information. Un lien émis par un administrateur venu du fournisseur cesse de fonctionner quand il part.

`php bin/sso.php` dit si le réglage fonctionne et sinon pourquoi, et **État** remarque un `client_secret` qui a expiré. Quand quelqu'un est refusé, le journal du serveur dit pourquoi, avec le nombre de groupes que le fournisseur a envoyés. Se déconnecter de StashBin ne déconnecte pas du fournisseur.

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

La création et la suppression deviennent alors accessibles à tout visiteur : plus de comptes, plus de page de connexion, `login.php` renvoie vers la page de création et le lien de suppression, que la page affiche alors une fois le secret créé, n'exige plus que son jeton.

> **⚠️ Ne le faites que si l'accès à l'instance est déjà restreint autrement** — réseau interne, VPN, proxy authentifiant. Sur l'Internet public, c'est un dépôt de secrets ouvert à l'écriture par n'importe qui.

Tout le reste est inchangé : le chiffrement se fait toujours dans le navigateur, le serveur ne lit toujours rien, le jeton de suppression reste stocké haché, la protection CSRF et les en-têtes de durcissement restent en place. Ces garanties sont vérifiées séparément sur une instance ouverte par la suite `tests/noauth.test.php`.
