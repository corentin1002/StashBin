# 🔐 StashBin

***English** · [Français](README.fr.md)*

> End-to-end encrypted secret sharing — creating a secret is restricted to authorised users (or open to everyone, your call), reading one only takes the link.

Inspired by [PrivateBin](https://github.com/PrivateBin/PrivateBin), with one key difference: **only authenticated accounts can create secrets**. This is not a fork — the code is a complete, independent rewrite with no line taken from the original project. No framework, no Composer dependency: PHP, SQLite (or MariaDB, MySQL, PostgreSQL), and the browser's WebCrypto.

---

## ✨ Features

- **End-to-end encryption** — the text is encrypted in the browser (AES-256-GCM); the server stores ciphertext only and can never read secrets.
- **Attached files** — certificates, keys, documents, with or without a text, up to 50 at once. Their names and content are encrypted together with the text: the server cannot tell that there are any. A little over 10 MiB in all by default (`max_size`), if PHP accepts as much; a page shows how the sending goes.
- **Authenticated creation** — accounts are managed from the interface or the CLI; without one, no secret can be created. Disabled by a single line (`'auth' => false`) for an open instance, when access is already restricted some other way.
- **Read by link** — the decryption key travels in the URL's `#` fragment, which is never sent to the server.
- **Optional password** — mixed into key derivation (PBKDF2-SHA256, 600,000 iterations); with it, the link alone is not enough.
- **Expiry** — from 1 hour to never, or a date and time of your own choosing, with automatic purging.
- **A number of reads** — one, a few, any number up to 100, or no limit; the last one destroys the secret. A confirmation screen comes before each, so that none is spent by mistake.
- **A QR code of the link** — for someone next to you, who scans it with their phone. The browser draws it, and shows it only once you unfold it: the server never sees the link.
- **Deletion link** — handed to the creator, usable only by a signed-in user.
- **Multilingual interface** — English, French and German, chosen from the browser's language or from the menu at the top of any page; adding a language means dropping a file into `src/lang/`.
- **Light or dark** — as the system says, or as chosen from the menu at the top of any page.
- **Company directory** — people sign in with their Active Directory or LDAP password, and lose access when they leave.
- **Single sign-on** — or with the company's own sign-in page, through OpenID Connect: Microsoft Entra ID, Google Workspace, Okta, Keycloak…
- **Storage of your choosing** — SQLite by default, with nothing to install and nothing to run; MariaDB, MySQL or PostgreSQL when you already have one. Adding an engine means dropping a file into `src/db/`.
- **Usable on a phone** — plain CSS, no framework: the layout reflows down to a 360px screen, fields stay at 16px so Safari iOS does not zoom in on focus, and tap targets reach 44px.
- **Installable** — a phone adds it to its home screen like an application, from the browser's menu or the button StashBin shows when the browser allows one. Nothing is kept on the device: it still needs the network.
- **An API** — a script creates secrets with a token, which each user creates, limits in time and revokes. It encrypts on its own side, with a small client supplied for Python, PowerShell or PHP, or leaves that to the server if you allow it.
- **An inventory for each creator** — every secret you made, named by the identifier its link carries, with its state (never read, read *n* times, destroyed after reading, deleted, expired), the log of accesses it received, a delete button while it still lives, and one button to clear every finished entry at once. Dates are shown in your own timezone. Secrets are never readable from that page: their key never left the browser that made them.
- **An administration** — create users and hand them a single-use link, by email if you like, disable or delete accounts, name administrators; a health page checks the installation and says what to fix, cron job included. Administrators see how many secrets an account has, never which ones or who read them.

## 🔍 How it works

```
┌─ Browser (creator) ─────────────────┐         ┌─ Server ─────────────────┐
│ random key K (256 bits)             │         │                          │
│ + optional password                 │  POST   │ stores the ciphertext,   │
│ → PBKDF2 → AES-256-GCM → ciphertext ┼────────▶│ never sees K nor the     │
│                                     │         │ password                 │
│ link = view.php?id=xxx#K            │         └──────────────────────────┘
└─────────────────────────────────────┘
                                                ┌─ Browser (reader) ───────┐
   The #K fragment is never transmitted to      │ reads K from the URL,    │
   the server: it stays in the browser.         │ decrypts locally         │
                                                └──────────────────────────┘
```

| Step | Detail |
|---|---|
| Encryption | AES-256-GCM, random 96-bit IV |
| Key derivation | PBKDF2-SHA256, 600,000 iterations, 128-bit salt |
| URL key | 256 random bits, base64url-encoded in the `#` fragment |
| Storage | SQLite, MariaDB, MySQL or PostgreSQL: encrypted payload + metadata (expiry, reads left) |

## 🚀 Quick start

### With Podman (recommended for trying it out)

```bash
./containers/stashbin.sh up          # PHP 8.4 + Apache
./containers/stashbin.sh user alice  # create an account
```

→ **http://127.0.0.1:8081**

The code is mounted from the project: any change shows up immediately, with no rebuild. The SQLite database lives in a volume, outside the code.

```bash
./containers/stashbin.sh up 8.5 nginx  # another version, another server
DB=mariadb ./containers/stashbin.sh up # against a MariaDB server, started beside it (or postgresql)
./containers/stashbin.sh down          # stop
./containers/stashbin.sh reset         # start over
./containers/stashbin.sh clean         # remove everything once you are done
```

`./containers/stashbin.sh test` replays the full journey — sign in, create, read back, burn after reading — across all eight combinations of version and server. See [`containers/README.md`](containers/README.md).

## 🧪 Tests

```bash
./tests/run.sh              # 698 tests, a few minutes
./tests/run.sh --db mariadb # the same suites against MariaDB (or mysql, postgresql)
./tests/run.sh --help       # options: version, server, database, full matrix…
```

The runner starts a fresh instance, plays the seven suites and tears everything down: nothing to set up, nothing to clean. The exit code is `0` if and only if everything passes.

| Suite | Tests | Scope |
|---|--:|---|
| Unit | 168 | Functions in `src/`: escaping, configuration, environment overrides, choice of engine, schema, purging, CSRF, language |
| API | 153 | Business rules over HTTP: storage, authentication, validation, lifetimes, number of reads, deletion, error codes |
| Security | 100 | Nothing outside `public/`, headers, session fixation, hashed storage, injection, language selection |
| Open instance | 27 | A second container without authentication: free creation, CSRF still required, guarantees unchanged |
| Company directory | 42 | Signing in from OpenLDAP and Active Directory (Samba), leaving, breakdowns, namesakes |
| Single sign-on | 24 | Signing in through Keycloak and a scripted provider, tampering, leaving, breakdowns |
| Browser | 184 | Real Chromium, then Firefox and WebKit, the engine of Safari: end-to-end cryptography, interface journeys, language served |

The browser tests exercise the part nothing else covers — `deriveKey`, `encryptText`, `decryptPayload` — and check that a ciphertext altered by a single bit is rejected. The whole set is validated by mutation: each feature is broken on purpose, and a test has to notice. See [`tests/README.md`](tests/README.md).

### With PHP alone

Requirements: PHP ≥ 8.1 with `pdo_sqlite` (`php-cli` + `php-pdo` on Fedora, `php-cli` + `php-sqlite3` on Debian/Ubuntu), or `pdo_mysql` for MariaDB and MySQL, or `pdo_pgsql` for PostgreSQL. The database must be SQLite ≥ 3.25, MariaDB ≥ 10.2, MySQL ≥ 8.0 or PostgreSQL ≥ 10; the tests run on MariaDB 11, MySQL 8.4 and PostgreSQL 18. No Composer dependency.

```bash
php bin/user.php add alice          # create an authorised account
php -S localhost:8080 -t public     # development server
```

## ✅ Compatibility

Verified by running the full application journey, with no deprecation and no warning:

| PHP | 8.3 | 8.4 | 8.5 | 8.6 |
|---|:-:|:-:|:-:|:-:|
| Compatible | ✅ | ✅ | ✅ | ✅ |

Under **Apache + mod_php** as well as **nginx + PHP-FPM** (tested from 8.3 to 8.6 on both servers). The tests also run on 8.1; 8.2 is expected to work.

**8.5 and 8.6 are the recommended choices**: 8.3 only receives security fixes (until 31 December 2027), and so does 8.4 from 2027 on (until 31 December 2028).

One detail worth knowing when moving up from PHP 8.3: from 8.4 onwards, the default bcrypt cost of `password_hash()` goes from 10 to 12. Existing accounts keep working without intervention, and move to the new cost the next time they sign in.

## 📦 Production deployment

**[DEPLOYMENT.md](DEPLOYMENT.md) is the step-by-step procedure**: installing on a server, updating, backing up, restoring. What follows is the summary.

> **⚠️ Two non-negotiable rules**
> 1. The document root must point at **`public/`**, never at the project root (otherwise `config.php` and the SQLite database would be exposed).
> 2. Serve over **HTTPS**: browsers do not encrypt over plain HTTP. Once a page has been opened over HTTPS, StashBin sends plain HTTP there by itself, and every link it gives is `https://`.

The `data/` directory must be writable by the PHP user (`www-data`, `apache`…) — on SQLite, which is the default; on a database server there is nothing to write there.

<details>
<summary><strong>Apache example</strong></summary>

```apache
<VirtualHost *:443>
    ServerName stash.example.com
    DocumentRoot /var/www/StashBin/public
    <Directory /var/www/StashBin/public>
        Require all granted
    </Directory>
    # Needs mod_headers. Without it, a page may run with yesterday's scripts
    # after an update.
    <Location /assets/>
        Header set Cache-Control "no-cache"
    </Location>
    # + SSL configuration
</VirtualHost>
```
</details>

<details>
<summary><strong>nginx example</strong></summary>

```nginx
server {
    listen 443 ssl;
    server_name stash.example.com;
    root /var/www/StashBin/public;
    index index.php;

    # Required: nginx caps request bodies at 1 MiB by default and returns a
    # 413 beyond that. Without this line, any secret over 1 MiB would be
    # rejected before reaching PHP, even though config.php allows 14 MiB.
    # Keep this value above `max_size`.
    client_max_body_size 16m;

    location / {
        try_files $uri $uri/ =404;
    }

    # Browsers ask before using a script again: after an update, a page must
    # not run with yesterday's.
    location /assets/ {
        add_header Cache-Control "no-cache";
    }

    location ~ \.php$ {
        # try_files before fastcgi_pass: without it, a URL shaped like
        # /nonexistent/x.php can cause another file to be executed.
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```
</details>

## 👥 User management

The first account is created from the command line — the sign-in page says how as long as there is none — and is an administrator. From then on, everything happens in the interface: the **Administration** has three tabs. **Status** shows the state of the instance. **Users** manages the accounts; naming an administrator and deleting an account ask for confirmation. **Invitations** creates accounts and hands out a link through which each person chooses their own password — it works once, for `invitation_hours` — then lists the pending links, to renew or cancel them. The same link resets a forgotten password. Nobody can act on their own account from there, so an administrator always remains.

When updating an instance that has a single account, that account becomes the administrator. With several, nothing says which one is: name it with `promote`.

**Sending the link by email** — set `mail_from` to the sender's address. The page that shows a new link then offers to send it, in any language on offer. Messages go through the mail program PHP is set up with (`sendmail_path`), which a container usually lacks: install `msmtp` or the like there. The recipient's address is not stored. Whoever can read that mailbox can use the link, once, until it expires.

The command line does the same, and is the way back in when nobody can administer the instance any more:

```bash
php bin/user.php add <name>      # create an account
php bin/user.php passwd <name>   # change the password
php bin/user.php del <name>      # revoke
php bin/user.php promote <name>  # make it an administrator (and back: demote)
php bin/user.php disable <name>  # close it, keeping everything (and back: enable)
php bin/user.php list            # list
```

In a container, the same subcommands go through the test-bench script, which runs them as `www-data`:

```bash
./containers/stashbin.sh user add alice
./containers/stashbin.sh user passwd alice
./containers/stashbin.sh user del alice
./containers/stashbin.sh user list
```

> Identity matters: an account created as `root` leaves the database unwritable by the web server, and the failure only shows up when creating a secret — not when signing in.

### Purging

Nobody can read a secret past its expiry, but its ciphertext is only wiped when somebody uses the instance. A quiet one needs a cron job, run as the web server's user, for instance in `/etc/cron.d/stashbin`:

```cron
*/15 * * * *  www-data  php /var/www/StashBin/bin/purge.php
```

The administration page gives the exact line for your server, to paste into `crontab -e`, and reports a job that has stopped running.

## ⚙️ Configuration

Everything happens in `config.php`, which holds nothing but literal values: write the one you want, there is nothing else to do.

| Setting | Default | Effect |
|---|---|---|
| `db` | `data/stashbin.sqlite` | Where the secrets are stored: a path for SQLite, an array for a database server (see below) |
| `auth` | `true` | Authentication required to create and delete |
| `server_encryption` | `false` | Whether a program may send a secret in the clear for the server to encrypt (see [API](#-api)) |
| `max_size` | `'14M'` | Maximum size of the encrypted payload, text and files together: these may take about three quarters of it, a little over 10 MiB. A number of bytes, or `'14M'`. When `post_max_size` in `php.ini` is lower (it is `8M` unless changed, about 6 MiB of files), it applies instead, and the form says so. Raising the limit means raising `post_max_size` in `php.ini` and `client_max_body_size` in nginx too, and `max_allowed_packet` on MariaDB or MySQL |
| `expirations` / `default_expiration` | 1 h → never, `1w` | Lifetimes on offer, beside the date and time a creator may pick |
| `trust_proxy` | `false` | Whether `X-Forwarded-For` and `X-Forwarded-Proto` may be believed. Turn it on **only** behind a proxy you control — and do turn it on there, or the session cookie loses its `Secure` flag and every access is logged as the proxy's |
| `access_log_max` | `100` | Accesses recorded per secret, after which later ones are dropped. Anyone holding a link can cause a row to be written |
| `access_log_days` | `90` | Days a reader's IP address and browser are kept; the date and the outcome stay. `null` keeps them as long as the entry |
| `secrets_per_page` | `50` | Entries shown at a time in a creator's inventory |
| `login_max_failures` / `login_max_failures_account` | `10` / `50` | Failed sign-ins tolerated from one address, and against one account whatever the address, before the next ones get a `429`. Behind a proxy, set `trust_proxy` too, or all visitors share one count |
| `login_window` | `900` | How long a failed sign-in counts, in seconds |
| `invitation_hours` | `72` | How long an invitation or password reset link stays usable, in hours |
| `mail_from` | empty | Address invitations are sent from (`STASHBIN_MAIL_FROM`). Empty, no email is ever sent and links are copied by hand |
| `default_locale` | `en` | Language served when the browser's is not translated |
| `session_name` | `stashbin` | Name of the session cookie, and the start of the others' (`stashbin_lang`, `stashbin_theme`…) |

Some of them also accept an environment variable, which is indispensable in a container where the file is mounted read-only: `STASHBIN_DB` for the database path, `STASHBIN_AUTH` for authentication, `STASHBIN_SERVER_ENCRYPTION` for encryption by the server, `STASHBIN_TRUST_PROXY` for the proxy, `STASHBIN_LOCALE` for the fallback language, `STASHBIN_MAX_SIZE` for the size limit, and `STASHBIN_DB_DRIVER`, `_HOST`, `_PORT`, `_NAME`, `_USER`, `_PASS`, `_SOCKET`, `_CHARSET` and `STASHBIN_LDAP_URI`, `_TYPE`, `_STARTTLS`, `_CA`, `_BASE`, `_BIND_DN`, `_BIND_PASS`, `_GROUP`, `_ADMIN_GROUP`, and `STASHBIN_SSO_ISSUER`, `_CLIENT_ID`, `_CLIENT_SECRET`, `_LABEL`, `_GROUP`, `_ADMIN_GROUP`, `_GROUPS_CLAIM`, `_NAME`, `_CA` for the connections below. The variable wins over the file when it is set and non-empty; absent, it changes nothing.

### Database

SQLite is the default and asks for nothing: a file, a directory PHP can write to, and the schema is created on first use.

To store the secrets in **MariaDB**, **MySQL** or **PostgreSQL**, give `db` an array rather than a path:

```php
'db' => [
    'driver' => 'mariadb',     // "mariadb", "mysql" or "postgresql"
    'host'   => '127.0.0.1',   // or 'socket' => '/run/mysqld/mysqld.sock'
    'port'   => 3306,          // 5432 for PostgreSQL
    'name'   => 'stashbin',
    'user'   => 'stashbin',
    'pass'   => '…',
],
```

Create the database and an account allowed to write to it beforehand — StashBin makes its own tables, but never a database, which takes a privilege an application has no business holding. On MariaDB or MySQL:

```sql
CREATE DATABASE stashbin CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
CREATE USER 'stashbin'@'localhost' IDENTIFIED BY '…';
GRANT ALL PRIVILEGES ON stashbin.* TO 'stashbin'@'localhost';
```

The binary collation is not a detail: identifiers are case-sensitive, and under a collation that ignores case two different secrets could be told apart no longer. StashBin creates its own tables that way whatever the database's default, and the setting above spares the question.

On PostgreSQL:

```sql
CREATE ROLE stashbin LOGIN PASSWORD '…';
CREATE DATABASE stashbin OWNER stashbin ENCODING 'UTF8' TEMPLATE template0;
```

There, a socket is named by its directory: `'socket' => '/var/run/postgresql'`. Nothing moves the secrets from one engine to another: choose before the first one.

Nothing else changes: the payload stays opaque to the server, the key still never leaves the browser, and the same test suites are played against each engine.

### Company directory

People can sign in with the password they already have in **Active Directory** or another **LDAP** server. This takes PHP's `ldap` extension and one setting:

```php
'ldap' => [
    'type'        => 'ad',     // Active Directory; 'ldap' for any other
    'uri'         => 'ldaps://dc1.example.org ldaps://dc2.example.org',
    'ca'          => '/etc/ssl/certs/company-ca.pem',
    'base'        => 'DC=example,DC=org',
    'bind_dn'     => 'CN=stashbin,OU=Services,DC=example,DC=org',
    'bind_pass'   => '…',
    'group'       => 'CN=StashBin,OU=Groups,DC=example,DC=org',
    'admin_group' => 'CN=StashBin admins,OU=Groups,DC=example,DC=org',
],
```

- **Accounts open by themselves** at the first sign-in, for the members of `group` — or for everybody in the directory without it. The password is checked by the directory and never stored here. Secrets are encrypted in the browser as always: the directory says who may create one, not what is in it.
- **`admin_group` names the administrators.** Without it, they are named from the users page. In Active Directory, groups inside groups count; the *primary* group of an account (usually "Domain Users") does not.
- **Leaving closes everything.** The directory is asked again every 15 minutes (`recheck`) about whoever is using a session or an API token. Somebody who was deleted, disabled or taken out of the group loses both. If the directory does not answer, its last answer holds for a day (`grace`).
- **The connection must be encrypted**, and the certificate valid: `ldaps://`, or `ldap://` with `'starttls' => true`. `ca` is only needed when the machine does not know the authority already.
- **`bind_dn` is an account that can read the directory**, and should be able to do nothing else. It needs to see the people, their groups and whether they are disabled.
- **`max_failures` (4)** wrong passwords for one person within `login_window`, and StashBin stops asking. Keep it below what locks an account in your directory, or a stranger could lock people out of their computers.
- **Keep an administrator created here**: they get in when the directory is down. An account created here is never opened by its namesake in the directory.

`php bin/directory.php` says whether the setting works and why not; `php bin/directory.php alice` what the directory says of somebody. To hand an existing account over with its secrets, `php bin/user.php link alice`; `unlink` takes it back.

`filter`, `login`, `name`, `id` and `stamp` can be added for a directory that names things its own way: `src/ldap.php` lists them. Outside Active Directory, a disabled account has no common definition: give a `filter` that leaves it out, such as `(&(objectClass=person)(!(nsAccountLock=TRUE)))`. A changed password closes the sessions opened before if the directory dates it (`pwdLastSet`, or `pwdChangedTime` with OpenLDAP's *ppolicy*).

The tests run against OpenLDAP and Samba as an Active Directory, not against Windows Server.

### Single sign-on

People can also sign in on the company's own page, with whatever it asks of them, such as a second factor. Any **OpenID Connect** provider will do: Microsoft Entra ID, Google Workspace, Okta, Keycloak… This takes PHP's `curl` extension and one setting:

```php
'sso' => [
    'issuer'        => 'https://login.microsoftonline.com/<tenant id>/v2.0',
    'client_id'     => '…',
    'client_secret' => '…',
    'label'         => 'Microsoft',     // the button: "Sign in with Microsoft"
    'group'         => '…',
    'admin_group'   => '…',
],
```

At the provider, declare StashBin as a **web application** with the return address `https://<your site>/sso.php`.

- **Accounts open by themselves** at the first sign-in, for the members of `group` — or for everybody the provider lets through without it. StashBin sees no password.
- **Groups have to be in the ID token**, in the claim named by `groups_claim` (`groups`). Entra ID gives object IDs rather than names, and stops listing them past 200: declare *app roles* there and set `'groups_claim' => 'roles'`. Okta may need `'scope' => 'openid profile email groups'`.
- **Google gives no groups, and its `issuer` is shared by every Google account.** To let your company in and nobody else, set `'groups_claim' => 'hd', 'group' => 'example.com'`, with your Workspace domain.
- **Leaving closes everything.** The provider is asked again every 15 minutes (`recheck`) about whoever is using a session or an API token. Taken out of the group, they lose both. When the provider only says that the access has ended, sessions close and API tokens stop until the next sign-in. If it does not answer, its last answer holds for a day (`grace`).
- **This relies on offline access** (`offline_access`), requested when the provider lists it. Without it, or with `'offline' => false`, people may have to sign in again every day, and an API token stops a day after its owner's last sign-in.
- **`issuer` has to be your company's own address.** One shared by all, such as Entra ID's `common`, is refused: it would let anybody in.
- **Keep an administrator created here**: they get in when the provider is down.
- **Existing accounts are not taken over.** Whoever has the same name as an account already here gets a new one, with a mark after the name. Programs use an [API token](#-api), not a password.

People are named after `preferred_username`, or their email address without it; `'name'` picks another claim. A link issued by an administrator from the provider stops working when they leave.

`php bin/sso.php` says whether the setting works and why not. Signing out of StashBin does not sign out of the provider.

The tests run against Keycloak, not against Entra ID, Google or Okta. SAML is not supported.

### Interface language

The interface is served in the visitor's language, deduced from the `Accept-Language` header their browser sends. A regional tag falls back to its language — `fr-CA` is served as `fr`.

**When none of the requested languages is translated, English is served** (`default_locale`), as the most widely read. A Spanish-speaking visitor therefore gets the English interface, never a half-translated page.

A menu at the top of every page changes it. It goes away while loading the page again would lose something: a secret being typed, one that can only be read once, a link shown only once. It relies on the `?lang=` parameter, which forces the language of a page, whatever the browser says:

```
https://example.org/index.php?lang=fr
```

The choice is kept for a year in a cookie of that browser (`stashbin_lang`, which holds nothing but the language), and nothing is recorded on the server. It is also carried over onto the links the application builds itself, for browsers that refuse cookies.

**Adding a language** — drop a file into `src/lang/`, named after its tag (`de.php`, `pt-br.php`), returning the same array of keys as `src/lang/fr.php`. Nothing else: the code discovers the languages on offer by listing that directory, and the menu follows, showing each under the name its file gives in `language.name`. An incomplete translation is accepted, missing keys being borrowed from another language rather than shown as identifiers.

Two roles not to be confused:

- **`default_locale` (`en`) is the language *served*** when negotiation finds nothing.
- **`src/lang/fr.php` is the *reference* language**: what a partial translation lacks is taken from `default_locale`, and from here as a last resort. StashBin is written in French, its strings are born there, and other languages translate them. Every key used in the code must therefore appear in it.

A unit test checks that every language on offer translates the reference in full, and that its `{placeholders}` match.

### Light and dark

The interface follows the system. The menu with the half-filled circle, at the top of every page, sets it to light or dark instead, or back to automatic. The colours change in place, so a secret being typed is not lost. Without JavaScript the page loads again, and the menu goes away where that would lose something.

The choice is kept for a year in a cookie of that browser (`stashbin_theme`, which holds nothing but the theme), and nothing is recorded on the server. Going back to automatic removes the cookie.

### Open instance, without authentication

```php
'auth' => false,        // in config.php
```

```bash
STASHBIN_AUTH=0 …                     # or through the environment
AUTH=0 ./containers/stashbin.sh up    # or on the test bench
```

Creation and deletion then become available to any visitor: no more accounts, no more sign-in page, `login.php` redirects to the creation page, and the deletion link requires nothing but its token.

> **⚠️ Only do this if access to the instance is already restricted some other way** — internal network, VPN, authenticating proxy. On the public Internet, this is a secret store open to writing by anyone.

Everything else is unchanged: encryption still happens in the browser, the server still reads nothing, the deletion token is still stored hashed, and CSRF protection and hardening headers stay in place. Those guarantees are verified separately against an open instance by the `tests/noauth.test.php` suite.

## 🔌 API

A script can create secrets with a token. It can do nothing else: no deletion, no list, no administration.

**Create the token** from the account menu, under **API tokens**: a name to recognise it by, and an expiry date if you want one. It is shown once, stored hashed, and can be revoked there at any time. Give each script its own. It is sent as `Authorization: Bearer` ([RFC 6750](https://www.rfc-editor.org/rfc/rfc6750)), and the secrets it creates appear in your list. Changing your password does not revoke your tokens; an administrator disabling the account deletes them.

The token says who you are; it does not encrypt anything. **The secret has to be encrypted before it is sent**, which the clients supplied do. Choose by what the machine has:

| On the machine | Use | Who encrypts |
|---|---|---|
| Linux or macOS, with Python | [`clients/stash.py`](clients/stash.py) | your machine |
| Windows | [`clients/stash.ps1`](clients/stash.ps1) | your machine |
| PHP | [`clients/stash.php`](clients/stash.php) | your machine |
| Nothing but `curl` | [the API directly](#with-curl-alone) | the server, if you allow it |

The username and password of an account also work (`curl -u`, HTTP Basic), but they open everything that account can do: prefer a token.

### With a client supplied

Each is a single file, to be copied wherever it is needed. It encrypts the secret, sends it and prints the link; the server never sees the text, the files, nor the key.

**Linux and macOS**, with Python ≥ 3.8. On Linux there is nothing to install: the script uses the OpenSSL library of the system. On macOS, or if the script asks for it, add the `cryptography` package (`python3 -m pip install cryptography`, `apt install python3-cryptography` or `dnf install python3-cryptography`):

```bash
export STASHBIN_URL=https://stash.example.com STASHBIN_TOKEN=stash_…
python3 stash.py --expire=1d --burn          # asks for the secret, which does not show
printf %s "$password" | python3 stash.py --expire=1d --burn
# https://stash.example.com/view.php?id=…#…
```

**Windows**, with the PowerShell that comes with it (5.1) or PowerShell 7. The first line lets scripts run in this window, and nowhere else:

```powershell
Set-ExecutionPolicy -Scope Process Bypass
$env:STASHBIN_URL = 'https://stash.example.com'; $env:STASHBIN_TOKEN = 'stash_…'
.\stash.ps1 -Expire 1d -Burn                 # asks for the secret, which does not show
$password | .\stash.ps1 -Expire 1d -Burn
```

**PHP** ≥ 8.1 with `openssl`: `php stash.php`, with the same options as `stash.py`. Without a pipe it asks for the secret too, but what you type shows.

| `stash.py`, `stash.php` | `stash.ps1` | |
|---|---|---|
| `--expire=1d` | `-Expire 1d` | `1h`, `1d`, `1w`, `1m`, `never`, or a date with its time and zone: `2027-01-31T18:00+01:00` |
| `--burn` | `-Burn` | Destroyed as soon as it is read |
| `--reads=3` | `-Reads 3` | Destroyed at the third reading, up to 100 |
| `--file=a.pdf --file=b.pem` | `-File a.pdf, b.pem` | Attaches files, up to 50; there may then be no text (`< /dev/null` in a script) |
| `--json` | `-Json` | Prints the deletion link as well |
| `--encrypt` | `-Encrypt` | [Encrypts without sending](#encrypting-it-yourself) |
| `--help` | `-Help` | Says all this |

Started from another program (`powershell -File stash.ps1 …`), `stash.ps1` takes one file only.

The variable `STASHBIN_SECRET_PASS` sets a password the reader must type.

In a terminal, the link comes with its **QR code**, for a phone to scan. A script that reads the output (`link=$(python3 stash.py …)`) gets the link alone.

### With curl alone

Here the text is sent as it is, over HTTPS, and **the server sees it go by**. This is refused (`encryption_disabled`) until you allow it with `'server_encryption' => true` in `config.php`.

```bash
export STASHBIN_TOKEN=stash_…

curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @- <<'JSON'
{"secret": "the text to share", "expire": "1d", "burn": true}
JSON
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1,"link":"https://stash.example.com/view.php?id=…#…"}
```

Written this way, in bash or zsh, neither the token nor the secret shows in the list of running commands, which any user of the machine can read.

| Field | Value |
|---|---|
| `secret` | The text to share, required |
| `expire` | `1h`, `1d`, `1w`, `1m` or `never`, as set by `expirations`; `default_expiration` when left out. Or `custom`, with `expires_at` |
| `expires_at` | The instant it expires, a Unix timestamp (`date -d '2027-01-31 18:00' +%s`), only with `"expire": "custom"` |
| `burn` | `true` to destroy it as soon as it is read, `false` when left out |
| `max_reads` | How many times it can be read before it is destroyed, from 1 to 100; no limit when left out. `1` is the same as `burn` |
| `password` | One the reader must type, none when left out |

The answer is a `201`, and `link` is what to send. `expires` (a Unix timestamp) and `max_reads` say what was understood, `null` meaning no limit. A field that is not in this table is refused by name (`unknown_field`), so that a slip of the finger never leaves a secret less protected than you asked. Creating is always a `POST`: `curl` does it by itself as soon as there is a `-d`, other tools have to be told. A `GET` reads a secret, and answers `invalid_id` without one.

The server encrypts the secret at once and keeps no trace of it: neither the text nor the key is written to the database, a log or a file. But whoever controls the server could read it on its way, which is not true of any other secret. The request is limited to 8 KiB: a larger one is refused, but PHP may already have put it in a temporary file, erased straight away. Behind a proxy, `link` is only right if the proxy passes the `Host` header. Attached files cannot go that way: use a client. To send the text a file holds: `jq -Rs '{secret: .}' file | curl … -d @-`.

### Encrypting it yourself

So that the server sees nothing, encrypt first and let `curl` send the result. This needs no setting:

```bash
# 1. Encrypt, on your machine: the request goes to secret.json, the key to key.txt
printf %s "$secret" | python3 stash.py --encrypt --expire=1d --burn > secret.json 2> key.txt

# 2. Send
curl https://stash.example.com/api.php \
  -H @<(printf 'Authorization: Bearer %s' "$STASHBIN_TOKEN") \
  -H 'Content-Type: application/json' \
  -d @secret.json
# {"id":"…","delete_token":"…","expires":1798639200,"max_reads":1}

# 3. The link: the "id" received, then the key, which was never sent
echo "https://stash.example.com/view.php?id=ID#$(cat key.txt)"
```

This is the simplest request a client in any language can produce. The clients write the format that can carry files, described further down (`"v": 3`), whether there are any or not, so that the server cannot tell:

```json
{
  "payload": { "v": 1, "iv": "…", "salt": "…", "iter": 600000, "pwd": 0, "ct": "…" },
  "expire": "1d",
  "burn": true
}
```

- `K` is 32 random bytes, `salt` 16, `iv` 12. All of them, and `ct`, are written in base64url without padding.
- The AES key is PBKDF2-SHA256 of `K` followed by the password if there is one, over `salt`, `iter` times, for 32 bytes. `pwd` is `1` when there is a password.
- `ct` is the UTF-8 text encrypted with AES-256-GCM, its 16-byte tag at the end.
- `expire` is one of the values above, or `custom` with `expires_at`, a Unix timestamp. `expire`, `burn` and `max_reads` may be left out. `password` does not go with a payload: it is refused.
- `idempotency_key`, optional, makes the request safe to send again when its answer was lost: 22 to 64 characters of base64url, drawn at random for each secret (16 bytes are enough). The same key with the same payload gives the first answer again instead of creating a second secret. Keep it to yourself, like the deletion token, which is worked out from it. Our pages and the clients send one and try twice by themselves; as `--encrypt` writes one too, `curl --retry 3 --retry-all-errors` is safe with `secret.json`. It does not go with `secret`.
- With `"v": 3`, which our own pages and the clients write, files can come along. What is encrypted is then four bytes for the length of a header, big-endian, the header, `{"text": "…", "files": [{"name": "report.pdf", "size": 1234}]}` in UTF-8 JSON, and the bytes of the files one after the other; without any, `files` is empty. `stashbin:3` is given to AES-GCM as additional data. The payload holds these six fields and no other, `iv` in exactly 16 characters and `salt` in 22. Secrets created before that may have `"v": 2`: one file at most, a header `{"text": "…", "name": "report.pdf"}` without `name` when there is none, and `stashbin:2`.
- A program that reads asks for `api.php?id=ID&v=3`. Without it, a secret of that format answers `409` and is left untouched, so that a program unable to read it does not use it up.
- The answer is a `201` with `id` and `delete_token`. The link is `view.php?id=ID#K`: **`K` never goes to the server**.

[`tests/vector.json`](tests/vector.json) is a worked example to check a client against, and [`tests/vector-files.json`](tests/vector-files.json) another with files. An error is a JSON object whose `error` is meant for people, and whose `code` never changes:

| Status | `code` | Meaning |
|---|---|---|
| 400 | `bad_request`, `bad_payload`, `incomplete_payload` | A field is missing or not of the right type |
| 400 | `unknown_field` | A field the API does not know, named in `error` |
| 400 | `bad_reads` | `max_reads` is not a whole number from 1 to 100, or contradicts `burn` |
| 400 | `unknown_expiration`, `bad_expiry` | `expire` is not on offer, or `expires_at` is past, or sent without `"expire": "custom"` |
| 401 | `bad_token` | Unknown, expired or revoked token |
| 401 | `bad_credentials`, `unauthorized` | Wrong username or password; nothing sent at all |
| 403 | `encryption_disabled` | `secret` was sent, and `server_encryption` is off |
| 403 | `https_required` | The call was made over plain HTTP |
| 404 | `not_found` | Reading only: this secret never existed, or is no longer there |
| 409 | `key_reused` | This `idempotency_key` has already served with another content or number of reads, or for a secret no longer there |
| 409 | `outdated_page` | Reading only: this secret has to be asked for with the `v` of its format, or a higher one |
| 413 | `too_large` | Over `max_size`, or over 8 KiB with `secret` |
| 415 | `json_expected` | `Content-Type: application/json` is missing |
| 429 | `throttled` | Too many failed sign-ins, or several calls at once with a username and password. Tokens have no such limit |
| 503 | `directory_down` | With a username and password only: the company directory does not answer |

Under Apache with PHP-FPM, add `CGIPassAuth On` to the `<Directory>` block, or PHP never sees the token and answers `unauthorized`. On an open instance, any credentials will do, but they must be sent.

## 🗂 Structure

```
config.php          settings (authentication, expiries, max size,
                    database path, fallback language)
containers/         multi-version test bench (see containers/README.md)
├── stashbin.sh     single driver: up, user, logs, down, reset, clean,
│                   list, test
├── Containerfile.apache    Apache + mod_php
├── Containerfile.nginx     nginx + PHP-FPM
├── nginx.conf              nginx server configuration
└── *-entrypoint.sh         startup for both stacks
public/             document root: pages, API, assets
├── index.php       secret creation (authenticated)
├── view.php        public reading
├── api.php         JSON API (create, read)
├── delete.php      confirmation page behind the deletion link
├── secrets.php     the creator's inventory: states and access log
├── account.php     changing one's own password
├── tokens.php      creating and revoking one's API tokens
├── invite.php      choosing a password through an invitation
├── admin.php       state and health of the instance (administrators)
├── users.php       accounts (administrators)
├── invitations.php creating a user, and the pending links (administrators)
├── login.php       sign-in; logout.php, signing out
├── about.php       purpose, version, licence, source code, how to install on a phone
├── manifest.php    what a browser needs to install it as an application
└── assets/         styles, and js/: crypto.js, then one module per page
tests/              full test set (see its README)
├── run.sh          single runner: builds, plays, cleans up
├── unit.test.php   functions in src/
├── api.test.php    business rules of the API
├── security.test.php  security guarantees
├── noauth.test.php    behaviour of the open instance
├── directory.test.php  signing in with a company directory
├── sso.test.php        signing in through an OpenID Connect provider
├── browser.test.mjs   cryptography and journeys, in a real browser
├── unit/, api/, security/, browser/   the tests of each suite, by subject
├── clients/        stash.ps1 from a PowerShell session, on Windows too
├── vector*.json    worked examples every client is checked against
└── lib.php         assertions and HTTP client, dependency-free
src/                shared code, one file per domain, loaded by bootstrap.php
├── config.php, database.php        settings, connection and schema
├── request.php, response.php       what comes in, what goes out
├── session.php, credentials.php    who is signed in; passwords, invitations
├── ldap.php, directory.php         asking a company directory; its people's accounts
├── oidc.php, sso.php               asking an OpenID Connect provider; signing in with it
├── accounts.php, inventory.php     accounts; a creator's own secrets
├── tokens.php                      API tokens
├── pastes.php, maintenance.php     the life of a secret; purging
├── encryption.php                  encrypting for a program, when allowed
├── theme.php                       light or dark
├── mail.php                        sending an invitation
└── health.php, html.php, i18n.php  health checks; shared markup; language
src/db/             one file per database engine on offer (sqlite.php, mysql.php, pgsql.php)
src/lang/           one file per language on offer (fr.php is the reference)
clients/            stash.py, stash.ps1 and stash.php: create a secret from a
                    script or a terminal; each stands on its own
bin/user.php        account management from the CLI
bin/directory.php   tells whether the company directory can be used
bin/sso.php         tells whether single sign-on can be used
bin/purge.php       wipes expired secrets, for cron
data/               SQLite database (created automatically; unused on a server)
└── .htaccess       "Require all denied": a guard rail in case the document
                    root is misconfigured and points at the project root
```

## 🛡 Security model

- The server **never** sees the plaintext, the key, or the optional password. One exception, off by default: with `server_encryption`, a program may hand it a secret to encrypt. It keeps nothing of it, but it does see it.
- **Attached files are never checked for viruses**: the server cannot read them, and says so to whoever opens the link. They are stored in the database like any secret and never as files, so nothing of them can run on the server. On the reader's side, their names are stripped of folders, invisible characters and anything that would disguise an extension, they are only ever offered as downloads, and the warning is firmer for programs and documents with macros.
- Creating a secret requires an account; reading one only requires the link (plus the password, if any).
- Deleting requires being signed in **and** either holding the token handed to the creator, or being the owner of the secret. Neither credential grants the other: a leaked deletion link is unusable by a stranger, and a signed-in stranger cannot delete what is not theirs. Opening the deletion link deletes nothing: it leads to a page with a button, and the token travels behind the `#`, so neither a link preview nor an access log gets hold of it.
- Those last two rules — and only those — fall away if the operator sets `'auth' => false`: an explicit choice, never the shipped default.
- **What the server does know**, and it is worth knowing: which account created which secret, and for every access the date, the reader's IP address as the web server saw it and the browser it declared. Nothing describes the content — not even a label — and the log exists to answer "did they read it?". The entry stays as long as its creator keeps it, but the address and the browser are erased after `access_log_days` (90 by default), and the reading page tells the reader what is recorded. An instance without authentication records none of it: no owner, no log.
- An administrator sees totals, never another account's secrets, nor who read them, and cannot change a setting from the interface: those stay in `config.php`. They can however issue a reset link for any account and use it themselves; its owner would notice, since their own password stops working. A link stops working when the administrator who issued it is demoted, disabled or deleted, and its target can cancel it.
- A single-use secret is claimed by a conditional write before it is served, so that simultaneous readers cannot each walk away with a copy. A secret that allows several reads counts them down in the same way: twenty people opening one that allows three are three to receive it.
- JavaScript is required to create and to read a secret, since that is where the encryption happens, and to follow a deletion or invitation link, whose token is behind the `#`. The pages concerned say so when it is off. Signing in, the inventory and the administration work without it. One exception: a browser that predates `<dialog>` commands (2025) needs the script to promote or delete an account from the interface; `bin/user.php` does both.
- An API token creates secrets and opens nothing else. It is shown once and stored hashed; only its owner can see that it exists, and disabling the account deletes it.
- "Stay signed in" is off unless ticked. It leaves a cookie valid for 30 days from signing in, of which the server keeps only a digest. Signing out withdraws it; changing the password or disabling the account withdraws it from every browser.
- `HttpOnly`/`SameSite` sessions, CSRF tokens, a strict CSP, hashed passwords (`password_hash`).
- What a compromised server can do: delete secrets, serve malicious JavaScript to future visitors. This is the same limit as PrivateBin — server integrity still matters.

## 📄 Licence

Distributed under the [MIT](LICENSE) licence.

StashBin is an independent implementation, written from scratch. The
[PrivateBin](https://github.com/PrivateBin/PrivateBin) project (zlib/libpng licence)
inspired its concept and security model, but no code comes from it: the mention
above is an acknowledgement, not a licence obligation.
