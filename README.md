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
- **Optional password** — mixed into key derivation (PBKDF2-SHA256, 600,000 iterations); with it, the link alone is not enough. The page and the clients can make one up, and give it next to the link.
- **Expiry** — from 1 hour to 30 days, or a date and time of your own choosing, with automatic purging.
- **A number of reads** — one unless you say otherwise, a few, any number up to 100, or no limit; the last one destroys the secret. A confirmation screen comes before each, so that none is spent by mistake.
- **Rules, if you want them** — a longest lifetime, a highest number of reads: set in `config.php`, they apply to the site and to the API alike.
- **A QR code of the link** — for someone next to you, who scans it with their phone. The browser draws it, and shows it only once you unfold it: the server never sees the link.
- **Deletion at any time** — from your list of secrets. A program also gets a deletion link, usable only by a signed-in user.
- **Multilingual interface** — English, French and German, chosen from the browser's language or from the menu at the top of any page; adding a language means dropping a file into `src/lang/`.
- **Light or dark** — as the system says, or as chosen from the menu at the top of any page.
- **Company directory** — people sign in with their Active Directory or LDAP password, and lose access when they leave.
- **Single sign-on** — or with the company's own sign-in page, through OpenID Connect: Microsoft Entra ID, Google Workspace, Okta, Keycloak…
- **Storage of your choosing** — SQLite by default, with nothing to install and nothing to run; MariaDB, MySQL or PostgreSQL when you already have one. Adding an engine means dropping a file into `src/db/`.
- **Usable on a phone** — plain CSS, no framework: the layout reflows down to a 360px screen, fields stay at 16px so Safari iOS does not zoom in on focus, and tap targets reach 44px.
- **Installable** — a phone adds it to its home screen like an application, from the browser's menu or the button StashBin shows when the browser allows one. Nothing is kept on the device: it still needs the network.
- **An API, if you open it** — closed by default. A script then creates secrets with a token, which each user creates, limits in time and revokes. It encrypts on its own side, with a small client supplied for Python, PowerShell or PHP, or leaves that to the server if you allow it.
- **An inventory for each creator** — every secret you made, named by the identifier its link carries, with its state (never opened, opened *n* times, destroyed once opened, deleted, expired), the log of accesses it received, a delete button while it still lives, and one button to clear every finished entry at once. Dates are shown in your own timezone. Secrets are never readable from that page: their key never left the browser that made them.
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

### With PHP alone

Requirements: PHP ≥ 8.1 with `pdo_sqlite` (`php-cli` + `php-pdo` on Fedora, `php-cli` + `php-sqlite3` on Debian/Ubuntu), or `pdo_mysql` for MariaDB and MySQL, or `pdo_pgsql` for PostgreSQL. The database must be SQLite ≥ 3.25, MariaDB ≥ 10.2, MySQL ≥ 8.0 or PostgreSQL ≥ 10; the tests run on MariaDB 11, MySQL 8.4 and PostgreSQL 18. No Composer dependency.

```bash
php bin/user.php add alice          # create an authorised account
php -S localhost:8080 -t public     # development server
```

## 📚 Documentation

| To… | Read |
|---|---|
| install, update, back up and restore | [DEPLOYMENT.md](DEPLOYMENT.md) |
| manage users, change a setting, connect a database, a company directory or single sign-on | [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md) |
| create secrets from a script or a terminal | [docs/API.md](docs/API.md) |
| find one's way in the code | [docs/STRUCTURE.md](docs/STRUCTURE.md) |
| try several versions of PHP and web servers | [containers/README.md](containers/README.md) |
| run the tests, or write one | [tests/README.md](tests/README.md) |
| change something, and know the rules | [CONTRIBUTING.md](CONTRIBUTING.md) |
| report a security problem, privately | [SECURITY.md](SECURITY.md) |
| know what changed | [CHANGELOG.md](CHANGELOG.md) |

## 📦 Production deployment

**[DEPLOYMENT.md](DEPLOYMENT.md) is the step-by-step procedure**: installing on a server, with Apache or nginx, updating, backing up, restoring.

> **⚠️ Two non-negotiable rules**
> 1. The document root must point at **`public/`**, never at the project root (otherwise `config.php` and the SQLite database would be exposed).
> 2. Serve over **HTTPS**: browsers do not encrypt over plain HTTP. Once a page has been opened over HTTPS, StashBin sends plain HTTP there by itself, and every link it gives is `https://`.

The `data/` directory must be writable by the PHP user (`www-data`, `apache`…) — on SQLite, which is the default; on a database server there is nothing to write there.

## ✅ Compatibility

Verified by running the full application journey, with no deprecation and no warning:

| PHP | 8.3 | 8.4 | 8.5 | 8.6 |
|---|:-:|:-:|:-:|:-:|
| Compatible | ✅ | ✅ | ✅ | ✅ |

Under **Apache + mod_php** as well as **nginx + PHP-FPM** (tested from 8.3 to 8.6 on both servers). The tests also run on 8.1; 8.2 is expected to work.

**8.5 and 8.6 are the recommended choices**: 8.3 only receives security fixes (until 31 December 2027), and so does 8.4 from 2027 on (until 31 December 2028).

One detail worth knowing when moving up from PHP 8.3: from 8.4 onwards, the default bcrypt cost of `password_hash()` goes from 10 to 12. Existing accounts keep working without intervention, and move to the new cost the next time they sign in.

## 🛡 Security model

- The server **never** sees the plaintext, the key, or the optional password. One exception, off by default: with `server_encryption`, a program may hand it a secret to encrypt. It keeps nothing of it, but it does see it.
- **Attached files are never checked for viruses**: the server cannot read them, and says so to whoever opens the link. They are stored in the database like any secret and never as files, so nothing of them can run on the server. On the reader's side, their names are stripped of folders, invisible characters and anything that would disguise an extension, they are only ever offered as downloads, and the warning is firmer for programs and documents with macros.
- Creating a secret requires an account; reading one only requires the link (plus the password, if any).
- Deleting requires being signed in **and** either holding the token handed to the creator, or being the owner of the secret. Neither credential grants the other: a leaked deletion link is unusable by a stranger, and a signed-in stranger cannot delete what is not theirs. Opening the deletion link deletes nothing: it leads to a page with a button, and the token travels behind the `#`, so neither a link preview nor an access log gets hold of it.
- Those last two rules — and only those — fall away if the operator sets `'auth' => false`: an explicit choice, never the shipped default.
- **What the server does know**, and it is worth knowing: which account created which secret, and for every access the date, the reader's IP address as the web server saw it and the browser it declared. Nothing describes the content — not even a label — and the log exists to answer "did they read it?". The entry stays as long as its creator keeps it, but the address and the browser are erased after `access_log_days` (90 by default), and the reading page tells the reader what is recorded. An instance without authentication writes neither an owner nor a log of its own. Your web server keeps a log too: see [what is kept, and for how long](docs/ADMINISTRATION.md#what-is-kept-and-for-how-long).
- An administrator sees totals, never another account's secrets, nor who read them, and cannot change a setting from the interface: those stay in `config.php`. They can however issue a reset link for any account and use it themselves; its owner would notice, since their own password stops working. A link stops working when the administrator who issued it is demoted, disabled or deleted, and the person it is for cancels it by changing their own password.
- A single-use secret is claimed by a conditional write before it is served, so that simultaneous readers cannot each walk away with a copy. A secret that allows several reads counts them down in the same way: twenty people opening one that allows three are three to receive it. The ciphertext is erased as soon as the reader's page has shown it, and **ten minutes after it was sent at the latest**: until then, the page that asked for it, and it alone, can ask again if the connection was cut. After that time nobody is given it, but without the [purge](docs/ADMINISTRATION.md#purging) its bytes stay in the database until the next visit.
- JavaScript is required to create and to read a secret, since that is where the encryption happens, and to follow a deletion or invitation link, whose token is behind the `#`. The pages concerned say so when it is off. Signing in, the inventory and the administration work without it. One exception: a browser that predates `<dialog>` commands (2025) needs the script to promote or delete an account from the interface; `bin/user.php` does both.
- An API token creates secrets and opens nothing else. It is shown once and stored hashed; only its owner can see that it exists, and disabling the account deletes it.
- "Stay signed in" is off unless ticked. It leaves a cookie valid for 30 days from signing in, of which the server keeps only a digest. Signing out withdraws it; changing the password or disabling the account withdraws it from every browser.
- `HttpOnly`/`SameSite` sessions, CSRF tokens, a strict CSP, hashed passwords (`password_hash`).

### What it protects from, and what it does not

| If somebody… | what they get |
|---|---|
| steals the database, or a backup of it | Ciphertext, without the keys. Who created what, who read it and when, in the clear |
| runs the server and only looks | The same. An administrator of the site sees totals alone |
| **takes control of the server**, or is the one who runs it and means harm | **Everything created or opened from then on, password included**: the server supplies the script that encrypts, and can supply another. What was created before stays closed unless it is opened again |
| gets into the mailbox or chat the link was sent in | The secret, as long as the link works. Hence a single read, a short expiry, and the password sent another way |
| sits at the reader's computer afterwards | The link, which the browser keeps in its history, and sometimes copies to other devices. It opens nothing once the secret has been destroyed, but a secret without a limit of reads opens until it expires |

The [clients](docs/API.md) for scripts encrypt with their own code: a server that was taken over cannot read what they send.

## 🧪 Tests

```bash
./tests/run.sh              # several hundred tests, a few minutes
./tests/run.sh --db mariadb # the same suites against MariaDB (or mysql, postgresql)
./tests/run.sh --help       # options: version, server, database, full matrix…
```

The runner starts a fresh instance, plays the seven suites and tears everything down: nothing to set up, nothing to clean. The exit code is `0` if and only if everything passes.

The browser tests exercise the part nothing else covers — `deriveKey`, `seal`, `open` — and check that a ciphertext altered by a single bit is rejected. The whole set is validated by mutation: each feature is broken on purpose, and a test has to notice. See [`tests/README.md`](tests/README.md).

## 📄 Licence

Distributed under the [MIT](LICENSE) licence.

StashBin is an independent implementation, written from scratch. The
[PrivateBin](https://github.com/PrivateBin/PrivateBin) project (zlib/libpng licence)
inspired its concept and security model, but no code comes from it: the mention
above is an acknowledgement, not a licence obligation.
