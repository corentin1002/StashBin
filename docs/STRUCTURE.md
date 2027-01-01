# Structure of the project

***English** · [Français](STRUCTURE.fr.md)* · [← README](../README.md)

What each file is for. The rules the code follows, and the traps it has met, are in [CONTRIBUTING.md](../CONTRIBUTING.md).

```
config.php          settings (authentication, expiries, max size,
                    database path, fallback language)
docs/               running an instance, the API, and this page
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
├── sso.php         the way to the single sign-on provider, and back
├── about.php       purpose, version, licence, source code, how to install on a phone
├── manifest.php    what a browser needs to install it as an application
└── assets/         style.css, app.css (the bar, lists, administration), dark.css
    └── js/         one module per page, and what they share (common.js):
                    crypto.js, all the encryption; link.js, the proof of the link;
                    content.js, text and files put together; upload.js, receive.js,
                    sending and receiving; limits.js, picked.js, result.js, parts
                    of the creation page; qr.js, the QR code; arrived.js, loaded
                    last, to say that every script is there
tests/              full test set (see its README)
├── run.sh          single runner: builds, plays, cleans up
├── unit.test.php   functions in src/
├── api.test.php    business rules of the API
├── security.test.php  security guarantees
├── noauth.test.php    behaviour of the open instance
├── directory.test.php  signing in with a company directory
├── sso.test.php        signing in through an OpenID Connect provider
├── browser.test.mjs   cryptography and journeys, in a real browser
├── unit/, api/, security/, directory/, sso/, browser/   the tests of each suite, by subject
├── clients/        stash.ps1 from a PowerShell session, on Windows too
├── vector*.json    worked examples every client is checked against
└── lib.php         assertions and HTTP client, dependency-free
src/                shared code, one file per domain, loaded by bootstrap.php
├── config.php, database.php        settings, connection and schema
├── request.php, response.php       what comes in, what goes out
├── session.php, credentials.php    who is signed in; passwords, invitations
├── attempts.php                    signing in, and slowing down whoever guesses
├── company.php                     accounts that belong to the company, and for how long
├── ldap.php, directory.php         asking a company directory; signing in through it
├── oidc.php, sso.php               asking an OpenID Connect provider; signing in with it
├── accounts.php, inventory.php     accounts; a creator's own secrets
├── tokens.php                      API tokens
├── creation.php                    what a request that creates one goes through
├── pastes.php, reading.php         a secret stored, deleted; read
├── maintenance.php                 purging
├── storage.php                     room left on the disk, and who takes it
├── rules.php                       what the administrator asks of new secrets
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
