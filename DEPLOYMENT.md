# Deploying StashBin

***English** · [Français](DEPLOYMENT.fr.md)*

From an empty server to a working instance, then how to update it, back it up and bring it back. The commands are for **Debian or Ubuntu**, typed as `root`; [other systems](#other-systems) and [shared hosting](#shared-hosting) follow. Replace `stash.example.com` with your own name throughout.

What each setting does is in [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md#configuration); this file only says what to do, in order.

## Before you start

- A domain name that already points at the server.
- Ports 80 and 443 open. HTTPS is not optional: without it, browsers refuse to encrypt and StashBin does nothing at all.
- PHP 8.3 or later (Debian 13, Ubuntu 24.04). 8.1 is tested too, and 8.2 is expected to work.

## Installing

### 1. Packages

With Apache:

```bash
apt install git sqlite3 cron curl apache2 libapache2-mod-php php-cli php-sqlite3 certbot python3-certbot-apache
```

With nginx:

```bash
apt install git sqlite3 cron curl nginx php-fpm php-cli php-sqlite3 certbot python3-certbot-nginx
```

### 2. The code

```bash
umask 022                                           # some servers hide new files from the web server
version=1.6.0                                       # the latest: github.com/corentin1002/StashBin/releases
git clone --branch "$version" https://github.com/corentin1002/StashBin.git /var/www/StashBin
cd /var/www/StashBin
git switch -c server                                # your settings are recorded there
chown root:www-data . && chmod 750 .
chown www-data:www-data data && chmod 750 data
```

The web server can read the code but not change it; `data/` is the only place it writes to.

### 3. Settings

The defaults suit a server that visitors reach directly. Edit `config.php` if:

- **a reverse proxy stands in front**: set `trust_proxy` to `true`, and the proxy itself as shown [further down](#behind-a-reverse-proxy);
- **you want MariaDB, MySQL or PostgreSQL**: install `php-mysql` or `php-pgsql`, create the database, then fill in `db` (see [Database](docs/ADMINISTRATION.md#database));
- **your company has an Active Directory or an LDAP server**: install `php-ldap`, fill in `ldap` (see [Company directory](docs/ADMINISTRATION.md#company-directory)), then run `php bin/directory.php`. `config.php` then holds a password: `chown root:www-data config.php && chmod 640 config.php`;
- **your company has a sign-in page of its own** (Microsoft Entra ID, Google Workspace, Okta, Keycloak): install `php-curl`, fill in `sso` (see [Single sign-on](docs/ADMINISTRATION.md#single-sign-on)), then run `php bin/sso.php`. Protect `config.php` in the same way;
- **you want invitations sent by email**: set `mail_from`.

Then record the change, on the server only, so that updates merge with it instead of stopping on it:

```bash
git -c user.name=server -c user.email=root@localhost commit -m "Local settings" config.php
```

> Never push from this copy: `config.php` may hold a database password.

### 4. The first account

```bash
runuser -u www-data -- php bin/user.php add alice
```

It is an administrator. The database is created at the same time, which is why this runs as `www-data`: created by `root`, the web server could not write to it.

### 5. The web server

**Apache** — in `/etc/apache2/sites-available/stashbin.conf`:

```apache
<VirtualHost *:80>
    ServerName stash.example.com
    DocumentRoot /var/www/StashBin/public
    <Directory /var/www/StashBin/public>
        AllowOverride None
        Require all granted
        # /view.php/anything is not one of our pages.
        AcceptPathInfo Off
    </Directory>
    # Browsers then never try plain HTTP again, even typed by hand, for a year, on
    # every port of this name: leave it out if anything else there has no HTTPS.
    Header always set Strict-Transport-Security "max-age=31536000"
    # Browsers ask before using a script again: after an update, a page must not
    # run with yesterday's.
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

**nginx** — in `/etc/nginx/sites-available/stashbin`:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name stash.example.com;
    root /var/www/StashBin/public;
    index index.php;

    # Above max_size, or nginx rejects large secrets by itself: its own limit
    # is 1 MiB.
    client_max_body_size 16m;

    # Browsers then never try plain HTTP again, even typed by hand, for a year, on
    # every port of this name: leave it out if anything else there has no HTTPS.
    add_header Strict-Transport-Security "max-age=31536000" always;

    location / {
        try_files $uri $uri/ =404;
    }

    # Browsers ask before using a script again: after an update, a page must
    # not run with yesterday's.
    location /assets/ {
        add_header Cache-Control "no-cache";
    }

    location ~ \.php$ {
        # Keep this line first: without it, an address like /nonexistent/x.php
        # can have another file executed.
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

In both cases certbot obtains the certificate, adds the HTTPS half of the configuration and renews it from then on.

StashBin never receives files the usual way: attached ones arrive encrypted, inside the request that creates the secret. PHP can therefore refuse all the others, which strangers would otherwise have it write to a temporary folder, unless another site on this server needs them. It also has to accept requests as large as `max_size`, or its own limit applies. PHP has a folder of settings for each way of running it; `8.4` is your version, as `php -v` gives it. With Apache, in `/etc/php/8.4/apache2/conf.d/90-stashbin.ini`, with nginx, in `/etc/php/8.4/fpm/conf.d/90-stashbin.ini`:

```ini
file_uploads = Off
post_max_size = 16M
```

Then reload what runs it: `systemctl reload apache2`, or `systemctl reload php8.4-fpm`.

### 6. The purge

In `/etc/cron.d/stashbin`:

```cron
*/15 * * * *  www-data  php /var/www/StashBin/bin/purge.php >/dev/null
```

### 7. Checking

- Sign in at `https://stash.example.com`, then open **Administration → Status**: it checks HTTPS, the document root, the database, the proxy and the purge, and says what to fix. The purge shows as missing until it has run once, within fifteen minutes.
- Create a secret and open its link in a private window.
- Make sure nothing outside `public/` is served. Both must answer `404`:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://stash.example.com/config.php
curl -s -o /dev/null -w '%{http_code}\n' https://stash.example.com/data/stashbin.sqlite
```

## Backing up

With SQLite, do not copy the file while the site runs: recent writes may sit in a second file beside it. In `/usr/local/sbin/stashbin-backup`:

```sh
#!/bin/sh
# Keeps one copy a day, for seven days.
set -eu
umask 077
source=/var/www/StashBin/data/stashbin.sqlite
dir=/var/backups/stashbin
file="$dir/stashbin-$(date +%F-%H%M%S).sqlite"
# sqlite3 would create a missing file, and back up nothing.
[ -s "$source" ] || { echo "No database at $source" >&2; exit 1; }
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

**With MariaDB, MySQL or PostgreSQL**, that script would find nothing to keep. The same file becomes, for a server on this machine where `root` connects without a password:

```sh
#!/bin/sh
# Keeps one copy a day, for seven days.
set -eu
umask 077
dir=/var/backups/stashbin
file="$dir/stashbin-$(date +%F-%H%M%S).sql"
# MariaDB or MySQL:
mysqldump --single-transaction stashbin > "$file"
# PostgreSQL:
# runuser -u postgres -- pg_dump --clean --if-exists stashbin > "$file"
# A copy cut short does not end with this line.
tail -n 20 "$file" | grep -qi 'dump complete'
find "$dir" -name 'stashbin-*.sql' -mtime +7 -delete
```

```bash
chmod 755 /usr/local/sbin/stashbin-backup
install -d -m 700 /var/backups/stashbin
echo '30 3 * * *  root  /usr/local/sbin/stashbin-backup' >> /etc/cron.d/stashbin
/usr/local/sbin/stashbin-backup
```

Keep a copy of `config.php` too, and send the backups to another machine: on this one, they do not survive its loss.

> **A backup remembers what the site has forgotten.** It still holds the ciphertext of secrets read, deleted or expired since. Nobody can decrypt it without the link, but that is a reason to keep backups for days, not years.
>
> **So does the journal of a database server.** MySQL keeps every change for 30 days by default, ciphertext included: `binlog_expire_logs_seconds = 86400` in its settings makes it a day. MariaDB and PostgreSQL keep less, for a time that depends on traffic. SQLite keeps nothing.

## Updating

Read the [changelog](CHANGELOG.md) first, then:

```bash
cd /var/www/StashBin
runuser -u www-data -- /usr/local/sbin/stashbin-backup    # without "runuser" if it is not SQLite
git rev-parse HEAD                                  # note it: the way back
umask 022
version=1.6.0                                       # the one you read about
git fetch --tags
git -c user.name=server -c user.email=root@localhost merge --no-edit "$version"
runuser -u www-data -- php bin/user.php list        # updates the database if needed
```

If the merge reports a conflict in `config.php`, the site is down until it is settled: `git merge --abort` puts the previous version back at once.

`config.php` may come back readable by everybody: if you had closed it, close it again (`chown root:www-data config.php && chmod 640 config.php`). The third number of a version changes for corrections, the second for anything new or different: read "Changed" in the changelog before those.

If PHP was set up with `opcache.validate_timestamps=0`, reload Apache or PHP-FPM as well. Finish with **Administration → Status**.

### Going back

```bash
git reset --hard <the commit noted above>
```

This discards any change to `config.php` that was not committed. If the update had changed the database, restore the backup taken just before as well.

## Restoring

Stop the web server (`apache2` or `nginx`) for the duration:

```bash
systemctl stop apache2 cron
cd /var/www/StashBin/data
rm -f stashbin.sqlite-wal stashbin.sqlite-shm
install -o www-data -g www-data -m 640 /var/backups/stashbin/<file>.sqlite stashbin.sqlite
runuser -u www-data -- php ../bin/user.php list
systemctl start apache2 cron
```

With another engine, in place of the two lines in the middle:

```bash
mysql stashbin < /var/backups/stashbin/<file>.sql
runuser -u postgres -- psql -q -v ON_ERROR_STOP=1 stashbin < /var/backups/stashbin/<file>.sql    # PostgreSQL
```

On a new server, install up to step 3, restore, then carry on from step 5.

If that server has no certificate yet, the restored database still sends visitors to HTTPS, where nobody answers. Have it forget, until an administrator signs in over HTTPS:

```bash
cd /var/www/StashBin
runuser -u www-data -- php -r 'require "src/bootstrap.php"; db()->prepare("DELETE FROM milestones WHERE name = ?")->execute(["https"]);'
```

> **Restoring also undoes what happened since the backup.** A single-use secret already read can be read again, a number of reads starts over from where it was, a deleted one is back, and so are disabled accounts, revoked tokens and old passwords. Restore the most recent backup, and disable again whatever has to be. Expired secrets stay unreadable.

## Changing the address

Links already sent lead to the old name for as long as their secrets live. **Keep that name, and have it redirect**: whoever takes it over after you would receive the whole link each time somebody opens one, its key included, and could read the secret.

1. Have both names answer over HTTPS, and redirect the old one, with the same path. Browsers carry over what follows the `#`. With nginx, in the old name's `server` block: `return 301 https://new.example.com$request_uri;`. With Apache: `Redirect permanent / https://new.example.com/`.
2. Set `public_url` if you use it, the return address at the single sign-on provider, and the address in every script: programs do not follow a redirection, which would take their token elsewhere.
3. Tell people to sign in again, and to install the application again on their phones.
4. Keep the old name until the last secret created under it has expired, and for good if some never do: **Administration → Status** counts those.

## Behind a reverse proxy

When another server handles HTTPS and passes requests on, StashBin only knows what that server tells it. Set `trust_proxy` to `true` in `config.php`, and make sure that visitors can only come through the proxy: anyone reaching StashBin directly could then write these headers themselves. With nginx as the proxy, in its HTTPS `server` block:

```nginx
location / {
    proxy_pass http://192.0.2.20;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    client_max_body_size 16m;
}
```

With Apache, after `a2enmod proxy_http headers`, in its `<VirtualHost *:443>`:

```apache
ProxyPass / http://192.0.2.20/
ProxyPassReverse / http://192.0.2.20/
ProxyPreserveHost On
RequestHeader set X-Forwarded-Proto "https"
```

The two `X-Forwarded` headers matter. Without `X-Forwarded-Proto`, the sign-in cookie is not protected; without `X-Forwarded-For`, all visitors share one address, and the failed sign-ins of one lock out the others. Apache adds the second by itself. **Administration → Status** says which one is missing, and shows your address as StashBin sees it.

**With two proxies in a row**, a CDN then nginx for instance, StashBin reads the address the last one saw: the first proxy's. The last one has to carry over what the first one said. With nginx, in the same `location`, in place of its `X-Forwarded-Proto` line, `192.0.2.10` being the first proxy:

```nginx
set_real_ip_from 192.0.2.10;
real_ip_header X-Forwarded-For;
proxy_set_header X-Forwarded-Proto $http_x_forwarded_proto;
```

## Other systems

- **Fedora, RHEL and the like**: the user is `apache` rather than `www-data`, the packages are `httpd php-fpm php-cli php-pdo`, and SELinux has to be told that `data/` is writable:

  ```bash
  semanage fcontext -a -t httpd_sys_rw_content_t '/var/www/StashBin/data(/.*)?'
  restorecon -R /var/www/StashBin/data
  ```

- **Apache with PHP-FPM**: add `CGIPassAuth On` to the `<Directory>` block, or the API never sees its tokens.
- **Containers**: those in `containers/` are a test bench, not a production image.

## Shared hosting

It takes SSH access, PHP 8.3 or later with `pdo_sqlite`, and a site whose document root can be chosen. Everything then runs as your own user:

1. `git clone --branch 1.6.0 https://github.com/corentin1002/StashBin.git` in your home directory, or wherever the host keeps its sites. Then close it to the other customers of the machine, who can sometimes read each other's files: `cd StashBin && git switch -c server && chmod 711 . && chmod 700 data && chmod 600 config.php`.
2. In the host's panel, point the site at the `public/` directory **inside** the clone, and turn on HTTPS. If the document root cannot be set to `public/`, choose another host.
3. `php bin/user.php add alice`. Check with `php -v` that the command line runs the same PHP as the site.
4. Add the line given by **Administration → Status** to `crontab -e`.

Updating and backing up work as above, without `runuser` and with paths of your own. After an update, `chmod 600 config.php` again.
