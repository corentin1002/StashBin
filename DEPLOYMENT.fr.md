# Déployer StashBin

*[English](DEPLOYMENT.md) · **Français***

D'un serveur vide à une instance qui fonctionne, puis comment la mettre à jour, la sauvegarder et la rétablir. Les commandes sont pour **Debian ou Ubuntu**, tapées en `root` ; [les autres systèmes](#autres-systèmes) et [l'hébergement mutualisé](#hébergement-mutualisé) viennent ensuite. Remplacez partout `stash.example.com` par votre propre nom.

Ce que fait chaque réglage est dans [docs/ADMINISTRATION.fr.md](docs/ADMINISTRATION.fr.md#configuration) ; ce fichier dit seulement quoi faire, dans l'ordre.

## Avant de commencer

- Un nom de domaine qui pointe déjà vers le serveur.
- Les ports 80 et 443 ouverts. HTTPS n'est pas facultatif : sans lui, les navigateurs refusent de chiffrer et StashBin ne fait rien du tout.
- PHP 8.3 ou plus récent (Debian 13, Ubuntu 24.04). 8.1 est testé aussi, et 8.2 devrait fonctionner.

## Installer

### 1. Les paquets

Avec Apache :

```bash
apt install git sqlite3 cron curl apache2 libapache2-mod-php php-cli php-sqlite3 certbot python3-certbot-apache
```

Avec nginx :

```bash
apt install git sqlite3 cron curl nginx php-fpm php-cli php-sqlite3 certbot python3-certbot-nginx
```

### 2. Le code

```bash
umask 022                                           # certains serveurs cachent les nouveaux fichiers au serveur web
version=1.6.0                                       # la dernière : github.com/corentin1002/StashBin/releases
git clone --branch "$version" https://github.com/corentin1002/StashBin.git /var/www/StashBin
cd /var/www/StashBin
git switch -c server                                # vos réglages y seront enregistrés
chown root:www-data . && chmod 750 .
chown www-data:www-data data && chmod 750 data
```

Le serveur web peut lire le code mais pas le modifier ; `data/` est le seul endroit où il écrit.

### 3. Les réglages

Les valeurs par défaut conviennent à un serveur que les visiteurs atteignent directement. Modifiez `config.php` si :

- **un proxy inverse est placé devant** : mettez `trust_proxy` à `true`, et réglez le proxy lui-même comme indiqué [plus bas](#derrière-un-proxy-inverse) ;
- **vous voulez MariaDB, MySQL ou PostgreSQL** : installez `php-mysql` ou `php-pgsql`, créez la base, puis remplissez `db` (voir [Base de données](docs/ADMINISTRATION.fr.md#base-de-données)) ;
- **votre entreprise a un Active Directory ou un serveur LDAP** : installez `php-ldap`, remplissez `ldap` (voir [Annuaire d'entreprise](docs/ADMINISTRATION.fr.md#annuaire-dentreprise)), puis lancez `php bin/directory.php`. `config.php` contient alors un mot de passe : `chown root:www-data config.php && chmod 640 config.php` ;
- **votre entreprise a sa propre page de connexion** (Microsoft Entra ID, Google Workspace, Okta, Keycloak) : installez `php-curl`, remplissez `sso` (voir [Connexion unique](docs/ADMINISTRATION.fr.md#connexion-unique)), puis lancez `php bin/sso.php`. Protégez `config.php` de la même façon ;
- **vous voulez envoyer les invitations par email** : renseignez `mail_from`.

Enregistrez ensuite ce changement, sur le serveur seulement, pour que les mises à jour fusionnent avec lui au lieu de s'arrêter dessus :

```bash
git -c user.name=server -c user.email=root@localhost commit -m "Réglages locaux" config.php
```

> Ne poussez jamais depuis cette copie : `config.php` peut contenir un mot de passe de base de données.

### 4. Le premier compte

```bash
runuser -u www-data -- php bin/user.php add alice
```

Il est administrateur. La base est créée au même moment, d'où l'identité `www-data` : créée par `root`, le serveur web ne pourrait pas y écrire.

### 5. Le serveur web

**Apache** — dans `/etc/apache2/sites-available/stashbin.conf` :

```apache
<VirtualHost *:80>
    ServerName stash.example.com
    DocumentRoot /var/www/StashBin/public
    <Directory /var/www/StashBin/public>
        AllowOverride None
        Require all granted
        # /view.php/autre-chose n'est pas une de nos pages.
        AcceptPathInfo Off
    </Directory>
    # Les navigateurs n'essaient alors plus jamais le HTTP simple, même tapé à la
    # main, pendant un an et sur tous les ports de ce nom : retirez cette ligne si
    # autre chose y est servi sans HTTPS.
    Header always set Strict-Transport-Security "max-age=31536000"
    # Le navigateur demande avant de réutiliser un script : après une mise à
    # jour, une page ne doit pas tourner avec celui d'hier.
    <Location /assets/>
        Header set Cache-Control "no-cache"
    </Location>
</VirtualHost>
```

```bash
a2enmod headers
a2ensite stashbin
apache2ctl configtest && systemctl reload apache2
certbot --apache -d stash.example.com
```

**nginx** — dans `/etc/nginx/sites-available/stashbin` :

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name stash.example.com;
    root /var/www/StashBin/public;
    index index.php;

    # Au-dessus de max_size, sinon nginx rejette de lui-même les gros secrets :
    # sa propre limite est de 1 Mio.
    client_max_body_size 16m;

    # Les navigateurs n'essaient alors plus jamais le HTTP simple, même tapé à la
    # main, pendant un an et sur tous les ports de ce nom : retirez cette ligne si
    # autre chose y est servi sans HTTPS.
    add_header Strict-Transport-Security "max-age=31536000" always;

    location / {
        try_files $uri $uri/ =404;
    }

    # Le navigateur demande avant de réutiliser un script : après une mise à
    # jour, une page ne doit pas tourner avec celui d'hier.
    location /assets/ {
        add_header Cache-Control "no-cache";
    }

    location ~ \.php$ {
        # Gardez cette ligne en premier : sans elle, une adresse comme
        # /inexistant/x.php peut faire exécuter un autre fichier.
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

```bash
ln -s /etc/nginx/sites-available/stashbin /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx
certbot --nginx -d stash.example.com
```

Dans les deux cas, certbot obtient le certificat, ajoute la moitié HTTPS de la configuration, puis le renouvelle de lui-même.

StashBin ne reçoit jamais de fichiers par la voie habituelle : les fichiers joints arrivent chiffrés, dans la requête qui crée le secret. PHP peut donc refuser tous les autres, qu'un inconnu lui ferait sinon écrire dans un dossier temporaire, à moins qu'un autre site de ce serveur n'en ait besoin. Il doit aussi accepter des requêtes aussi grandes que `max_size`, sinon c'est sa propre limite qui s'applique. PHP a un dossier de réglages pour chaque façon de l'exécuter ; `8.4` est votre version, celle que donne `php -v`. Avec Apache, dans `/etc/php/8.4/apache2/conf.d/90-stashbin.ini`, avec nginx, dans `/etc/php/8.4/fpm/conf.d/90-stashbin.ini` :

```ini
file_uploads = Off
post_max_size = 16M
```

Rechargez ensuite ce qui l'exécute : `systemctl reload apache2`, ou `systemctl reload php8.4-fpm`.

### 6. La purge

Dans `/etc/cron.d/stashbin` :

```cron
*/15 * * * *  www-data  php /var/www/StashBin/bin/purge.php >/dev/null
```

### 7. Vérifier

- Connectez-vous sur `https://stash.example.com`, puis ouvrez **Administration → État** : la page contrôle HTTPS, le document root, la base, le proxy et la purge, et dit quoi corriger. La purge est signalée comme absente tant qu'elle n'a pas tourné une fois, dans le quart d'heure.
- Créez un secret et ouvrez son lien dans une fenêtre privée.
- Assurez-vous que rien n'est servi en dehors de `public/`. Les deux adresses doivent répondre `404` :

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://stash.example.com/config.php
curl -s -o /dev/null -w '%{http_code}\n' https://stash.example.com/data/stashbin.sqlite
```

## Sauvegarder

Avec SQLite, ne copiez pas le fichier pendant que le site tourne : des écritures récentes peuvent se trouver dans un second fichier, à côté. Dans `/usr/local/sbin/stashbin-backup` :

```sh
#!/bin/sh
# Garde une copie par jour, pendant sept jours.
set -eu
umask 077
source=/var/www/StashBin/data/stashbin.sqlite
dir=/var/backups/stashbin
file="$dir/stashbin-$(date +%F-%H%M%S).sqlite"
# sqlite3 créerait un fichier absent, et ne sauvegarderait rien.
[ -s "$source" ] || { echo "Aucune base dans $source" >&2; exit 1; }
sqlite3 "$source" ".backup '$file'"
[ "$(sqlite3 "$file" 'PRAGMA integrity_check')" = ok ]
sqlite3 "$file" 'SELECT COUNT(*) FROM users' >/dev/null
find "$dir" -name 'stashbin-*.sqlite' -mtime +7 -delete
```

```bash
chmod 755 /usr/local/sbin/stashbin-backup
install -d -o www-data -g www-data -m 700 /var/backups/stashbin
echo '30 3 * * *  www-data  /usr/local/sbin/stashbin-backup' >> /etc/cron.d/stashbin
runuser -u www-data -- /usr/local/sbin/stashbin-backup
```

**Avec MariaDB, MySQL ou PostgreSQL**, ce script ne trouverait rien à garder. Le même fichier devient, pour un serveur sur cette machine où `root` se connecte sans mot de passe :

```sh
#!/bin/sh
# Garde une copie par jour, pendant sept jours.
set -eu
umask 077
dir=/var/backups/stashbin
file="$dir/stashbin-$(date +%F-%H%M%S).sql"
# MariaDB ou MySQL :
mysqldump --single-transaction stashbin > "$file"
# PostgreSQL:
# runuser -u postgres -- pg_dump --clean --if-exists stashbin > "$file"
# Une copie interrompue ne finit pas par cette ligne.
tail -n 20 "$file" | grep -qi 'dump complete'
find "$dir" -name 'stashbin-*.sql' -mtime +7 -delete
```

```bash
chmod 755 /usr/local/sbin/stashbin-backup
install -d -m 700 /var/backups/stashbin
echo '30 3 * * *  root  /usr/local/sbin/stashbin-backup' >> /etc/cron.d/stashbin
/usr/local/sbin/stashbin-backup
```

Gardez aussi une copie de `config.php`, et envoyez les sauvegardes sur une autre machine : sur celle-ci, elles ne survivent pas à sa perte.

> **Une sauvegarde se souvient de ce que le site a oublié.** Elle contient encore le chiffré des secrets lus, supprimés ou expirés depuis. Personne ne peut le déchiffrer sans le lien, mais c'est une raison de garder les sauvegardes quelques jours, pas des années.
>
> **Le journal d'un serveur de base de données aussi.** MySQL garde chaque modification pendant 30 jours par défaut, chiffré compris : `binlog_expire_logs_seconds = 86400` dans ses réglages ramène cela à un jour. MariaDB et PostgreSQL gardent moins, pour une durée qui dépend du trafic. SQLite ne garde rien.

## Mettre à jour

Lisez d'abord le [changelog](CHANGELOG.md) (en anglais), puis :

```bash
cd /var/www/StashBin
runuser -u www-data -- /usr/local/sbin/stashbin-backup    # sans « runuser » si ce n'est pas SQLite
git rev-parse HEAD                                  # à noter : c'est le retour possible
umask 022
version=1.6.0                                       # celle dont vous avez lu les changements
git fetch --tags
git -c user.name=server -c user.email=root@localhost merge --no-edit "$version"
runuser -u www-data -- php bin/user.php list        # met la base à jour si besoin
```

Si la fusion signale un conflit dans `config.php`, le site est arrêté tant qu'il n'est pas réglé : `git merge --abort` remet aussitôt la version précédente.

`config.php` peut redevenir lisible par tous : si vous l'aviez fermé, refermez-le (`chown root:www-data config.php && chmod 640 config.php`). Le troisième nombre d'une version change pour des corrections, le deuxième pour tout ce qui est nouveau ou différent : lisez alors « Changed » dans le changelog.

Si PHP est réglé avec `opcache.validate_timestamps=0`, rechargez aussi Apache ou PHP-FPM. Terminez par **Administration → État**.

### Revenir en arrière

```bash
git reset --hard <le commit noté plus haut>
```

Toute modification de `config.php` qui n'était pas enregistrée par un commit est perdue. Si la mise à jour avait changé la base, restaurez aussi la sauvegarde faite juste avant.

## Restaurer

Arrêtez le serveur web (`apache2` ou `nginx`) le temps de l'opération :

```bash
systemctl stop apache2 cron
cd /var/www/StashBin/data
rm -f stashbin.sqlite-wal stashbin.sqlite-shm
install -o www-data -g www-data -m 640 /var/backups/stashbin/<fichier>.sqlite stashbin.sqlite
runuser -u www-data -- php ../bin/user.php list
systemctl start apache2 cron
```

Avec un autre moteur, à la place des deux lignes du milieu :

```bash
mysql stashbin < /var/backups/stashbin/<fichier>.sql
runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 stashbin < /var/backups/stashbin/<fichier>.sql    # PostgreSQL
```

Sur un nouveau serveur, installez jusqu'à l'étape 3, restaurez, puis reprenez à l'étape 5.

Si ce serveur n'a pas encore de certificat, la base restaurée envoie quand même les visiteurs vers HTTPS, où personne ne répond. Faites-le-lui oublier, jusqu'à ce qu'un administrateur se connecte en HTTPS :

```bash
cd /var/www/StashBin
runuser -u www-data -- php -r 'require "src/bootstrap.php"; db()->prepare("DELETE FROM milestones WHERE name = ?")->execute(["https"]);'
```

> **Restaurer annule aussi ce qui s'est passé depuis la sauvegarde.** Un secret à usage unique déjà lu peut l'être de nouveau, un nombre de lectures repart d'où il en était, un secret supprimé est de retour, tout comme les comptes désactivés, les tokens révoqués et les anciens mots de passe. Restaurez la sauvegarde la plus récente, et désactivez à nouveau ce qui doit l'être. Les secrets expirés restent illisibles.

## Changer d'adresse

Les liens déjà envoyés mènent à l'ancien nom tant que leurs secrets vivent. **Gardez ce nom, et faites-le rediriger** : qui le reprendrait après vous recevrait le lien entier à chaque ouverture, clé comprise, et pourrait lire le secret.

1. Faites répondre les deux noms en HTTPS, et redirigez l'ancien, avec le même chemin. Les navigateurs conservent ce qui suit le `#`. Avec nginx, dans le bloc `server` de l'ancien nom : `return 301 https://new.example.com$request_uri;`. Avec Apache : `Redirect permanent / https://new.example.com/`.
2. Changez `public_url` si vous l'utilisez, l'adresse de retour chez le fournisseur de connexion unique, et l'adresse dans chaque script : les programmes ne suivent pas une redirection, qui emmènerait leur token ailleurs.
3. Prévenez qu'il faut se reconnecter, et réinstaller l'application sur les téléphones.
4. Gardez l'ancien nom jusqu'à ce que le dernier secret créé sous ce nom ait expiré, et pour toujours si certains n'expirent jamais : **Administration → État** les compte.

## Derrière un proxy inverse

Quand un autre serveur s'occupe du HTTPS et transmet les requêtes, StashBin ne sait que ce que ce serveur lui dit. Mettez `trust_proxy` à `true` dans `config.php`, et assurez-vous que les visiteurs ne peuvent passer que par le proxy : qui atteindrait StashBin directement pourrait écrire ces en-têtes lui-même. Si le proxy est nginx, dans son bloc `server` en HTTPS :

```nginx
location / {
    proxy_pass http://192.0.2.20;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    client_max_body_size 16m;
}
```

Si c'est Apache, après `a2enmod proxy_http headers`, dans son `<VirtualHost *:443>` :

```apache
ProxyPass / http://192.0.2.20/
ProxyPassReverse / http://192.0.2.20/
ProxyPreserveHost On
RequestHeader set X-Forwarded-Proto "https"
```

Les deux en-têtes `X-Forwarded` comptent. Sans `X-Forwarded-Proto`, le cookie de connexion n'est pas protégé ; sans `X-Forwarded-For`, tous les visiteurs partagent une seule adresse, et les échecs de connexion de l'un bloquent les autres. Apache ajoute le second de lui-même. **Administration → État** dit lequel manque, et montre votre adresse telle que StashBin la voit.

**Avec deux proxys à la suite**, un CDN puis nginx par exemple, StashBin lit l'adresse que le dernier a vue : celle du premier proxy. Le dernier doit reprendre ce que le premier a dit. Avec nginx, dans le même `location`, à la place de sa ligne `X-Forwarded-Proto`, `192.0.2.10` étant le premier proxy :

```nginx
set_real_ip_from 192.0.2.10;
real_ip_header X-Forwarded-For;
proxy_set_header X-Forwarded-Proto $http_x_forwarded_proto;
```

## Autres systèmes

- **Fedora, RHEL et apparentés** : l'utilisateur est `apache` et non `www-data`, les paquets sont `httpd php-fpm php-cli php-pdo`, et il faut dire à SELinux que `data/` est accessible en écriture :

  ```bash
  semanage fcontext -a -t httpd_sys_rw_content_t '/var/www/StashBin/data(/.*)?'
  restorecon -R /var/www/StashBin/data
  ```

- **Apache avec PHP-FPM** : ajoutez `CGIPassAuth On` au bloc `<Directory>`, sinon l'API ne voit jamais ses tokens.
- **Conteneurs** : ceux de `containers/` sont un banc d'essai, pas une image de production.

## Hébergement mutualisé

Il faut un accès SSH, PHP 8.3 ou plus récent avec `pdo_sqlite`, et un site dont on peut choisir le document root. Tout tourne alors sous votre propre utilisateur :

1. `git clone --branch 1.6.0 https://github.com/corentin1002/StashBin.git` dans votre dossier personnel, ou là où l'hébergeur range ses sites. Fermez-le ensuite aux autres clients de la machine, qui peuvent parfois lire les fichiers de leurs voisins : `cd StashBin && git switch -c server && chmod 711 . && chmod 700 data && chmod 600 config.php`.
2. Dans le panneau de l'hébergeur, faites pointer le site sur le dossier `public/` **à l'intérieur** du clone, et activez HTTPS. Si le document root ne peut pas être `public/`, choisissez un autre hébergeur.
3. `php bin/user.php add alice`. Vérifiez avec `php -v` que la ligne de commande utilise le même PHP que le site.
4. Ajoutez à `crontab -e` la ligne que donne **Administration → État**.

Mettre à jour et sauvegarder se font comme plus haut, sans `runuser` et avec vos propres chemins. Après une mise à jour, refaites `chmod 600 config.php`.
