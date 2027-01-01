# Running StashBin

***English** · [Français](ADMINISTRATION.fr.md)* · [← README](../README.md)

For whoever installs an instance and looks after it: its users, its settings, its connections to a database, a company directory or a sign-in page. Installing, updating and backing up are in [DEPLOYMENT.md](../DEPLOYMENT.md).

## User management

The first account is created from the command line — the sign-in page says how as long as there is none — and is an administrator. From then on, everything happens in the interface: the **Administration** has three tabs. **Status** shows the state of the instance. **Users** manages the accounts; naming an administrator and deleting an account ask for confirmation. Deleting says how many of its secrets can still be read, and keeps them or destroys them with it: once the account is gone, nobody can. Disabling closes an account without deleting it, except for its API tokens, which do not come back. **Invitations** creates accounts and hands out a link through which each person chooses their own password — it works once, for `invitation_hours` — then lists the pending links, to renew or cancel them. The same link resets a forgotten password. Nobody can act on their own account from there, so an administrator always remains. Whoever stops being an administrator, or leaves, takes the links they issued with them: the page says for whom to create new ones.

When updating an instance that has a single account, that account becomes the administrator. With several, nothing says which one is: name it with `promote`.

**Sending the link by email** — set `mail_from` to the sender's address. The page that shows a new link then offers to send it, in any language on offer. Messages go through the mail program PHP is set up with (`sendmail_path`), which a container usually lacks: install `msmtp` or the like there. The recipient's address is not stored. Whoever can read that mailbox can use the link, once, until it expires. `mail_from` is what the recipient sees; messages that could not be delivered go back to the sender the mail program announces, set there (`from` in `msmtp`, or `-f` in `sendmail_path`), and some servers refuse a message when the two do not match.

**Signing in** lasts two hours without a visit and a day at most, or 30 days for whoever ticks "Stay signed in".

**The server's log says who did what**: each action on an account, with the administrator who took it, each refused sign-in and each address turned away. Lines start with `StashBin:`, in the log PHP writes its errors to. A name that belongs to no account is left out, since people type their password there; nothing is ever said of a secret.

The command line does the same, and is the way back in when nobody can administer the instance any more:

```bash
php bin/user.php add <name>      # create an account
php bin/user.php passwd <name>   # change the password
php bin/user.php del <name>      # delete; --delete-secrets or --keep-secrets if some can still be read
php bin/user.php promote <name>  # make it an administrator (and back: demote)
php bin/user.php disable <name>  # close it, keeping all but its API tokens (and back: enable)
php bin/user.php list            # list
php bin/user.php space           # what the secrets of each account take up
```

In a container, the same subcommands go through the test-bench script, which runs them as `www-data`:

```bash
./containers/stashbin.sh user add alice
./containers/stashbin.sh user passwd alice
./containers/stashbin.sh user del alice
./containers/stashbin.sh user list
```

> Identity matters: an account created as `root` would leave the database unwritable by the web server, and the failure would only show up when creating a secret — not when signing in. With SQLite, these commands refuse to run as `root` and give the line to type instead.

## Purging

Nobody can read a secret past its expiry, but its ciphertext is only wiped when somebody uses the instance. So it is for a single-use secret whose reader never said it had arrived, ten minutes after it was opened. A quiet one needs a cron job, run as the web server's user, for instance in `/etc/cron.d/stashbin`:

```cron
*/15 * * * *  www-data  php /var/www/StashBin/bin/purge.php >/dev/null
```

The administration page gives the exact line for your server, to paste into `crontab -e`, and reports a job that has stopped running.

**When the server's clock jumps by more than three days**, nothing that expired is erased for a day: a clock set wrong for an hour destroyed secrets that were still good. They stay unreadable in the meantime. **Status** says so, and **Purge now** confirms that the time is right. A site nobody visited for three days, without a cron job, sees the same message.

**When the disk of a SQLite database runs low**, creating a secret is refused (`507`) while there is still room for three of the largest ones: signing in, reading and deleting all write, and would otherwise stop together. **Status** shows what is left, and `php bin/user.php space` which accounts take the most. Deleting secrets lets the file use its own space again; it does not shrink.

## What is kept, and for how long

An IP address is personal data in many countries, and the people who open a link are often from outside. This is what to answer if somebody asks.

| What | Until |
|---|---|
| The ciphertext of a secret | It is destroyed, deleted or expired, then up to one purge later |
| Its dates, its size, whether it takes a password, and its owner | Its owner removes the entry from the list |
| Who opened it: date, IP address, browser | The address and browser go after `access_log_days` (90 days), the date with the entry. `access_log_max` at `0` records none of it |
| **The log of your web server**: address, browser, page and identifier of the secret, never its key | You decide: 14 days on Debian, by `/etc/logrotate.d/`. StashBin cannot shorten it |
| Accounts: name, creation, last sign-in, hashed password | The account is deleted |
| API tokens: their name, last use, a hash | They are revoked |
| Failed sign-ins: hashes of the name and address | About a quarter of an hour, then the next attempt erases them |
| "Stay signed in": a hash | 30 days, or signing out |
| With single sign-on, a token to ask the provider again, encrypted | The access ends |
| The log of PHP: who did what to an account, and why somebody was turned away | As your server keeps it |
| Your [backups](../DEPLOYMENT.md#backing-up): all of the database | You delete them: what was erased since is still there |

To keep no log of the readers on the web server either, in the site's configuration: `access_log off;` with nginx, `CustomLog /dev/null combined` with Apache. You will then not see who tried what on a bad day.

## Configuration

Everything happens in `config.php`, which holds nothing but literal values: write the one you want, there is nothing else to do.

| Setting | Default | Effect |
|---|---|---|
| `db` | `data/stashbin.sqlite` | Where the secrets are stored: a path for SQLite, an array for a database server (see below) |
| `auth` | `true` | Authentication required to create and delete |
| `api` | `false` | Whether programs may create secrets, with a token or an account (see [API](API.md)). It stops programs that present themselves as such: somebody with an account can still script the pages of the site, as on any site |
| `server_encryption` | `false` | With `api`, whether a program may send a secret in the clear for the server to encrypt (see [API](API.md)) |
| `max_size` | `'14M'` | Maximum size of the encrypted payload, text and files together: these may take about three quarters of it, a little over 10 MiB. A number of bytes, `'14M'` or `'14 MB'`. When `post_max_size` in `php.ini` is lower (it is `8M` unless changed, about 6 MiB of files), it applies instead, and the form says so. Raising the limit means raising `post_max_size` in `php.ini` and `client_max_body_size` in nginx too, `memory_limit` in `php.ini` to five times as much, and `max_allowed_packet` on MariaDB or MySQL |
| `expirations` / `default_expiration` | 1 h → 30 days, `1w` | Lifetimes on offer, beside the date and time a creator may pick. `'never' => null` adds one without an end: such a secret stays readable until somebody deletes it |
| `default_reads` | `1` | How many times a secret can be read, as the form offers it to start with; `null` for no limit. Its author can change it. Programs are not concerned: they say what they want |
| `max_lifetime` / `max_reads` | `null` / `null` | [Rules](#rules-for-new-secrets) every new secret has to follow |
| `trust_proxy` | `false` | Whether `X-Forwarded-For` and `X-Forwarded-Proto` may be believed. Turn it on **only** behind a proxy you control — and do turn it on there, or the session cookie loses its `Secure` flag and every access is logged as the proxy's. The proxy has [lines of its own](../DEPLOYMENT.md#behind-a-reverse-proxy) to add |
| `public_url` | empty | The address visitors use, such as `https://example.org/stash/`. Empty, it is read off each request. Only needed behind a proxy that adds a folder or does not pass the name on: the links the server writes itself, for a program or single sign-on, would lead nowhere |
| `access_log_max` | `100` | Accesses recorded per secret, after which later ones are dropped. Anyone holding a link can cause a row to be written. `0` records nothing |
| `access_log_days` | `90` | Days a reader's IP address and browser are kept; the date and the outcome stay. `null` keeps them as long as the entry |
| `secrets_per_page` | `50` | Entries shown at a time in a creator's inventory |
| `login_max_failures` | `10` | Failed sign-ins tolerated on one account from one address, before the next ones get a `429`. A new password starts the count again |
| `login_max_failures_address` / `login_max_failures_account` | `50` / `50` | The same from one address, whatever the account, and on one account, whatever the address. An office often shares one address, hence one count: raise the first for a large one. Behind a proxy, set `trust_proxy` too, or all visitors share one count |
| `login_window` | `900` | How long a failed sign-in counts, in seconds |
| `invitation_hours` | `72` | How long an invitation or password reset link stays usable, in hours |
| `mail_from` | empty | Address invitations are sent from (`STASHBIN_MAIL_FROM`). Empty, no email is ever sent and links are copied by hand |
| `default_locale` | `en` | Language served when the browser's is not translated |
| `session_name` | `stashbin` | Name of the session cookie, and the start of the others' (`stashbin_lang`, `stashbin_theme`…). Over HTTPS, the two that open an account start with `__Host-`, so that a neighbouring site cannot set them |

Some of them also accept an environment variable, which is indispensable in a container where the file is mounted read-only: `STASHBIN_DB` for the database path, `STASHBIN_AUTH` for authentication, `STASHBIN_API` for the API, `STASHBIN_SERVER_ENCRYPTION` for encryption by the server, `STASHBIN_TRUST_PROXY` for the proxy, `STASHBIN_PUBLIC_URL` for the address of the site, `STASHBIN_LOCALE` for the fallback language, `STASHBIN_MAX_SIZE` for the size limit, `STASHBIN_MAX_LIFETIME` and `STASHBIN_MAX_READS` for the rules, and `STASHBIN_DB_DRIVER`, `_HOST`, `_PORT`, `_NAME`, `_USER`, `_PASS`, `_SOCKET`, `_CHARSET` and `STASHBIN_LDAP_URI`, `_TYPE`, `_STARTTLS`, `_CA`, `_BASE`, `_BIND_DN`, `_BIND_PASS`, `_GROUP`, `_ADMIN_GROUP`, `_FILTER`, `_MAX_FAILURES`, `_LOCKOUT_RESET`, `_RECHECK`, `_GRACE`, and `STASHBIN_SSO_ISSUER`, `_CLIENT_ID`, `_CLIENT_SECRET`, `_LABEL`, `_GROUP`, `_ADMIN_GROUP`, `_GROUPS_CLAIM`, `_NAME`, `_CA`, `_SCOPE`, `_OFFLINE`, `_RECHECK`, `_GRACE` for the connections below. The variable wins over the file when it is set and non-empty; absent, it changes nothing.

### Rules for new secrets

Everyone chooses how long a secret lasts and how many times it can be read. You can set limits to that:

```php
'max_lifetime'      => 604800,   // a week at most, in seconds
'max_reads'         => 5,        // five reads at most; 1 makes every secret single-use
```

Each stands on its own. The form then only offers what is allowed, and the server refuses the rest (`against_rules`), whether it comes from the site or from a program. A script that gives no `max_reads` has to start doing so once there is a limit.

- **Secrets already created are left as they are.** To shorten one, its creator deletes it and makes another.
- **The lifetimes on offer** are those of `expirations` that fit, and `default_expiration` gives way to the longest of them when it does not. At least one has to fit: for less than an hour, add a shorter one to `expirations`.
- **A password cannot be required**: the server never sees it, and would have to take the author's word. Everyone remains free to set one.
- **A value that makes no sense stops creation**, rather than leaving you to believe that the rule applies. The administration page (`/admin.php`) reports it, and the server's log says which one.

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
- **`admin_group` names the administrators.** Without it, they are named from the users page. In Active Directory, groups inside groups count; the *primary* group of an account (usually "Domain Users") does not. A group that shows no member is taken for a mistake in the setting: nobody gets in, and nobody is thrown out.
- **Leaving closes everything.** The directory is asked again every 15 minutes (`recheck`) about whoever is using a session or an API token. Somebody who was deleted, disabled or taken out of the group is signed out, and their API tokens stop until they are back. The users page says so. What they shared can still be opened: delete the account with its secrets to end that too. If the directory does not answer, its last answer holds for a day (`grace`).
- **The connection must be encrypted**, and the certificate valid: `ldaps://`, or `ldap://` with `'starttls' => true`. `ca` is only needed when the machine does not know the authority already.
- **`bind_dn` is an account that can read the directory**, and should be able to do nothing else. It needs to see the people, their groups and whether they are disabled.
- **Two numbers keep a stranger from locking people out of their computers**, if your directory locks accounts after some wrong passwords. `max_failures` (4) is how many StashBin passes on for one person before it stops asking: keep it below your lockout threshold. `lockout_reset` (30) is how many minutes without a failure your directory takes to start counting again ("Reset account lockout counter after" in Windows): do not set it any shorter than that. Somebody who used up their attempts waits for the product of the two, two hours by default. The right password, typed before that, clears the count.
- **Keep an administrator created here**: they get in when the directory is down. An account created here is never opened by its namesake in the directory: on the day you turn the directory on, those who already had one go on with their old password until you hand it over (`link`, below).
- **Turned away with the right password?** The page cannot say so without telling a stranger that the password is right. The server's log does: not in the group, password to be changed first, account created here under the same name.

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
- **Google gives no groups, and its `issuer` is shared by every Google account in the world.** Single sign-on stays off until you say whom to let in: `'groups_claim' => 'hd', 'group' => 'example.com'`, with your Workspace domain.
- **Leaving closes everything.** The provider is asked again every 15 minutes (`recheck`) about whoever is using a session or an API token. Taken out of the group, or disabled there, they are signed out and their API tokens stop until they are back. What they shared can still be opened. If it does not answer, its last answer holds for a day (`grace`).
- **This relies on offline access** (`offline_access`), requested when the provider lists it, and in its own way from Google. Without it, or with `'offline' => false`, people may have to sign in again every day, and an API token stops a day after its owner's last sign-in.
- **`issuer` has to be your company's own address.** One shared by all, such as Entra ID's `common`, is refused: it would let anybody in.
- **Keep an administrator created here**: they get in when the provider is down.
- **Existing accounts are not taken over by themselves.** Whoever has the same name as an account already here gets a new one, with a mark after the name. To give them their old one back, with the secrets and tokens of both, have them sign in once, then `php bin/user.php link alice alice~3f2a1b`. Programs use an [API token](API.md), not a password.

People are named after `preferred_username`, or their email address without it; `'name'` picks another claim. A link issued by an administrator from the provider stops working when they leave.

`php bin/sso.php` says whether the setting works and why not, and **Status** notices a client secret that ran out. When somebody is turned away, the server's log says why, with how many groups the provider sent. Signing out of StashBin does not sign out of the provider.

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

Creation and deletion then become available to any visitor: no more accounts, no more sign-in page, `login.php` redirects to the creation page, and the deletion link, which the page then shows once the secret is created, requires nothing but its token.

> **⚠️ Only do this if access to the instance is already restricted some other way** — internal network, VPN, authenticating proxy. On the public Internet, this is a secret store open to writing by anyone.

Everything else is unchanged: encryption still happens in the browser, the server still reads nothing, the deletion token is still stored hashed, and CSRF protection and hardening headers stay in place. Those guarantees are verified separately against an open instance by the `tests/noauth.test.php` suite.
