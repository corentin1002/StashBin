# Changelog

Every notable change to StashBin is documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [1.6.0] - 2027-01-01

### Changed

- **The API is closed by default.** Programs can create secrets only once the administrator sets `'api' => true` in `config.php`, or `STASHBIN_API=1`. **If scripts already use your instance, add this line when you update**: until then they are answered `api_closed`. Tokens are kept and can still be revoked, and the site itself is not affected.
- **A secret is read once, unless its author chooses otherwise.** The form used to start without a limit. `default_reads`, in `config.php`, changes that; programs are not concerned.
- With accounts, the page no longer shows a deletion link next to the one to send, which was easy to mistake for it. The list of secrets deletes just as well.
- "Specific date and time" starts from tomorrow at the same time, and no longer from two minutes ahead.
- **The clients no longer send what is on the standard input along with `--file`**, unless `--stdin` asks for it: in a loop, it was the rest of the list, for the wrong person. They stop and say so, rather than leave a text out.
- **"Never" is no longer among the lifetimes on offer.** Such a secret outlived even the account of its author. To offer it again, add `'never' => null` to `expirations` in `config.php`; until then, scripts that ask for it are answered `unknown_expiration`. Secrets already created are left as they are.
- `php bin/user.php del` stops when some secrets of the account can still be read, and wants `--delete-secrets` or `--keep-secrets`.
- `'max_size' => '14MB'` is understood, and so is a number in quotes. A value that makes no sense is replaced by the one delivered, and **Status** names it: it used to stop every creation, with nothing to say why.
- Signing in lasts two hours without a visit and a day at most, unless "Stay signed in" is ticked. It used to depend on the server, some twenty minutes on most.
- Updating signs everybody out once, where the site is on HTTPS: the session cookie has another name.
- **Somebody the company no longer vouches for keeps their API tokens, stopped.** They used to be deleted when a person left the group of the directory, and a mistake there cost every script its token. They work again if the person comes back. Disabling an account still deletes them.
- When the company directory turns somebody away although their password is right (not in the group, password to be changed, account created here under the same name), the server's log says why, and the sign-in page where to look.
- **Single sign-on with Google is off until `group` is set.** Without it, anybody with a Google account could open one here, and **Status** was green. If that is your case, give your domain **before updating**: see [Single sign-on](docs/ADMINISTRATION.md#single-sign-on).
- In the access log, a browser is named in plain words ("Chrome, Windows"), what it declares in full being one click away, and a long log shows its ten latest accesses first.
- On MariaDB and MySQL, creating a secret and opening one's list no longer read whole tables.
- The sign-in page says which password to type when there is a company directory.
- The README says what StashBin does not protect from: whoever takes control of the server can read everything created or opened from then on.
- **PHP 8.3 is now the oldest version supported**, instead of 8.1. PHP no longer fixes security flaws in 8.1 and 8.2. Debian 12 and Ubuntu 22.04 come with those: update the system, or PHP, before StashBin.

### Added

- `public_url`, the address of the site, for the links the server writes itself behind a proxy that changes it. Nothing to set otherwise.
- Once a secret is created, the page says until when it can be read and how many times.
- Files can be dropped onto the creation page. One that was used to open in its place, and the text was lost.
- **Deleting an account says how many of its secrets can still be read**, and can destroy them with it. Nobody could delete them afterwards.
- The page of users can be searched, and comes fifty at a time.
- **Status** shows the room left on the disk, the time of the server, and how many secrets never expire. `php bin/user.php space` says which accounts take the most.
- The deployment guide covers changing the address of a site, and backing up MariaDB, MySQL and PostgreSQL. It installs a release rather than the work in progress.
- The server's log says what administrators do to accounts, which sign-ins are refused, and which addresses are turned away.
- Signing in leads to the page that asked for it, and the sign-in page says what to do about a forgotten password.
- The users page shows whose access the company has closed, and since when.
- `EXAMPLE\alice`, as Windows has people write it, is understood when signing in through Active Directory.
- "Stay signed in" exists for single sign-on too, as a second link under the button. The provider is still asked every quarter of an hour.
- `php bin/user.php link alice alice~3f2a1b` hands an account from before single sign-on over to the person, with its secrets. They used to start again with an empty list.
- Every detail of the `ldap` and `sso` settings can be given by an environment variable, for a container whose `config.php` cannot be changed.
- `SECURITY.md`, linked from the About page: a private way to report a flaw, and how to hear about a release that fixes one.
- Advice on sending a secret, on the About page and one click away from the form: how many reads, how to give the password, what to do after a mistake.
- `CONTRIBUTING.md`: what StashBin promises, the tests that hold it, and the traps already met. All of it was in French only.

### Fixed

- **A session that ends while a secret is being written no longer costs the text and the files.** The page sends again by itself once signed in elsewhere, and otherwise opens the sign-in page in a new tab.
- **The link of a secret, shown once, can no longer be lost by a wrong click**: as long as nobody has copied it, leaving the page or creating another secret asks first.
- **A connection cut while a secret arrives no longer loses it.** The server had already destroyed it, and the sender read that it had been opened. The page that asked for it now gets it again, by itself or when loaded again, for ten minutes, and nobody else does. A single-use secret is therefore erased as soon as it has been shown, or ten minutes later at the latest, rather than at the instant it is sent. A number of reads is not counted down twice either.
- **A damaged link no longer destroys a single-use secret**, nor does its identifier alone, as found in the log of a web server. The page now shows that it holds the key, without telling the key: otherwise nothing is given and nothing is touched. This protects the secrets created from now on. **Update the server before the clients**: an older server refuses what the new ones send (`unknown_field`). A program that reads secrets has to send `X-Link-Proof`, described in the API documentation.
- **The password of a secret is asked for before it is fetched**, and no longer after: whoever did not have it at hand lost a single-use secret by pressing the button. The browser also asks before leaving as soon as the secret is on its way.
- The list of secrets says "opened" rather than "read": the server cannot know whether the reader had the right password.
- The reading page says how much of a large secret has arrived.
- A link followed by a full stop, a bracket or a space opens, and the right link pasted over a damaged one loads.
- The reader can show the password they type, and a space picked up when copying it no longer makes it incorrect, nor do accents typed on another system.
- "How to use one", on the tokens page, leads to the API documentation again.
- **Status says what the proxy is missing**, with the line to add, instead of advising to turn `trust_proxy` on and off at once. It notices two proxies in a row, which make all visitors share one address, and shows yours as StashBin sees it. The deployment guide now shows how to set the proxy.
- Behind a proxy that does not say that visitors are on HTTPS, pages no longer redirect to themselves for ever.
- "Create another secret" starts from the usual lifetime as well, and no longer from "Never" when that was the last choice. The form can no longer be changed while it is being sent, which changed nothing of what was. An old browser unable to draw the QR code still gives the link.
- A page whose script did not arrive says so, rather than staying empty. On a phone, pulling the page down no longer loads it again over a secret.
- To a screen reader, each button that copies or shows says what.
- **`stash.py` lost the text, without a word**, when it was not UTF-8 and a file came along. And several lines pasted into `stash.py` or `stash.ps1` were cut to the first, most of a private key for one: they are refused. `stash.php` no longer adds an end of line to what is typed.
- `stash.ps1` refuses an empty `-Expire` instead of ignoring it, and says `0` when it succeeds whatever ran before.
- The clients say why a server could not be reached and where a redirection leads, and `stash.py` gives the link on the error output when it cannot write it: the secret exists.
- **Ten wrong passwords no longer lock a whole office out.** They were counted for the address, which everybody there may share: a script left with an old password was enough. They now count for the account from that address, and fifty are needed for the address itself (`login_max_failures_address`). A new password, chosen by a link, opens the account at once.
- The button to sign out, on a page opened before signing in again, did nothing and said nothing. It now says that you are still signed in.
- A browser that refuses cookies is told so when signing in, rather than "session expired" for ever. One whose cookie is damaged gets another.
- **A disk that fills up no longer stops everything.** With SQLite, creating a secret is refused while there is still room to sign in, read and delete; nobody could, not even to make room.
- **A server clock set wrong no longer destroys secrets that are still good.** When it jumps by more than three days, nothing is erased for a day, and **Status** says so. It also notices a cron job that stopped behind a date to come.
- **The backup script of the guide reported success without a database to back up.** If you use it, take the new one from [DEPLOYMENT.md](DEPLOYMENT.md#backing-up).
- In the list, an expired secret is dated by its expiry and no longer by the day it was erased, "opened 100 times" says "at least" when the log is full, and the page says that a robot may have opened the link.
- A time that the server finds already past is explained in plain words, and the messages about a link cut short no longer speak of tokens.
- The commands in `bin/` refuse to run as `root` with SQLite, which locked the site out of its database, and give the line to type instead. The cron line no longer sends an email every fifteen minutes.
- Disabling an account was said to lose nothing, when it deletes its API tokens. It asks first when there are some.
- Taking an administrator's rights away cancels the links they issued: the page now says for whom.
- The page of an invitation says at once that the link is no longer good, rather than once a password is chosen, and names the account.
- A name is recognised whatever its capitals, and two names can no longer differ by them alone, nor by a character that cannot be seen. A phone no longer adds a capital to the name typed.
- `php bin/user.php` refuses words it does not understand: `add boss --admin` created an ordinary account without a word. `unlink` no longer replaces the password of a local account.
- Mistyping your current password in **My account** while the directory is down no longer ends in an internal error.
- **While the company directory or the single sign-on provider is down, the site no longer slows down for everybody**, people reading a secret included. One visitor a minute waits for it, two seconds at most, and the others are told at once. An incomplete entry in the directory no longer passes for a breakdown.
- With two directory servers, losing the first one no longer adds ten seconds to every sign-in.
- **A mistake in the `group` of the company directory no longer passes for an empty group.** Everybody was signed out within a quarter of an hour, and their API tokens deleted, while **Status** said that all was well.
- **Status** notices a client secret that is wrong or ran out at the single sign-on provider. It said that all was well while nobody could sign in.
- An outage at the single sign-on provider is no longer told as "you do not have access", and the server's log says why somebody was turned away: not in the group, or a group the provider never sends.
- With `'offline' => false`, people signed in through the provider stay for the day that is documented, and their API tokens as long. Access ended after half an hour without a visit.
- **With Google, somebody who leaves the company is noticed within a quarter of an hour**, like everywhere else, instead of a day. People no longer have to sign in again every day, nor API tokens stop overnight. Each person is asked to agree once more.
- Clicking twice on the button of the single sign-on provider, or opening it in two tabs, no longer makes both fail.
- Turned away under one account of the single sign-on provider, you can choose another: it asks again who you are, instead of sending you straight back.
- A script whose token cannot be checked because the company directory or the provider is down is told so (`503`, `directory_down`), and no longer that its token was revoked.
- On an open instance, whoever was signed in when authentication was turned off is no longer recorded as the owner of what they create.
- An invisible character that Windows puts before a text no longer ends up in a secret created by a script, and the one it puts at the end of a line no longer ends up in a password given to `bin/user.php`, which asks for it twice when it is typed.
- On a phone, the chosen date comes right after the list it belongs to, the button that copies a long text stays within reach, and the menus no longer cut each other. Printed, a secret is dark on white even for somebody in dark mode.
- The API reference lists every error code, and says that reading through the API uses up a read.

### Security

- **A stranger could lock people's Windows accounts from the sign-in page**, by spacing wrong passwords out, where a company directory locks accounts after some failures. StashBin forgot failures after fifteen minutes, the directory only after a pause without any. **If yours waits more than 30 minutes, set `lockout_reset`** in the `ldap` setting. Somebody who used up their four attempts now waits two hours instead of fifteen minutes.
- **A stranger could put a site out of reach with a single request**, when it stood behind a proxy that passes on the `X-Forwarded-Proto` header visitors write, as nginx does unless told otherwise, with `trust_proxy` on. Every page then redirected to itself, for everybody, until a line was deleted from the database. Only a signed-in administrator can now establish that the site answers over HTTPS. **If that happened to yours, updating is enough**: pages open again, and an administrator's next visit settles it.
- A secret sent in the older format (`"v": 1`) is checked as strictly as the others: what no browser could open is refused (`bad_payload`), and so is any field beyond the six described, such as a title, which the server could have read.
- The browser of whoever creates a secret no longer writes the text, the password or the link to its own disk, to open its tabs again, and going back no longer shows the text. Nor does it check its spelling, which some do by sending it to their maker, or translate the secret on the reading page, which changed it.
- The clients keep a token meant for this very machine away from the proxy set on it. `stash.php` no longer shows the secret when PHP has no `openssl`. The examples keep the token out of the history of the shell.
- Over HTTPS, a site on a neighbouring name can no longer plant a session of its own in a visitor's browser, and so receive the secrets they create.
- A form on another site could replace the session of a visitor with an empty one, and sign them out.
- The SQLite database is created closed to the other accounts of the machine, and what is erased from it is always overwritten. On shared hosting, **close your folder** as the [deployment guide](DEPLOYMENT.md#shared-hosting) now says.
- **The sign-in page no longer tells which names exist in the company directory.** The fifth wrong password was answered differently for somebody who exists, and so was an enormous one.
- While the company directory was down, wrong passwords for the accounts created on the instance were not counted: they could be guessed without limit.
- The installation guide has browsers keep to HTTPS (`Strict-Transport-Security`), and pages refuse to be framed by browsers too old for `frame-ancestors`.

## [1.5.0] - 2027-01-01

### Added

- **Rules for every new secret**, set by the administrator in `config.php`: a longest lifetime (`max_lifetime`) and a highest number of reads (`max_reads`). None is imposed by default. The form only offers what they allow, and the API refuses the rest with `against_rules`. Secrets already created are left as they are.
- **A button that makes up a password**, with a choice of length and characters, and `--generate` in the clients.
- **The password is given next to the link** once the secret is created, typed or made up, to be sent another way. It is hidden until asked for, and a button copies it, there and in the form.

## [1.4.0] - 2026-12-29

### Added

- **A QR code of the sharing link**, for someone next to you: they scan it with their phone. It is drawn in the browser, so the server still never sees the link, and stays folded until you open it, because whoever sees the code has the link.
- **Clients that need no PHP**: `clients/stash.py` for Linux, with nothing to install where OpenSSL is, and macOS (with the `cryptography` package), and `clients/stash.ps1` for Windows, with nothing to install. They encrypt on the machine that sends, files included, and have the options of `stash.php`.
- **The three clients** ask for the secret when nothing is piped to them, and show the QR code of the link in a terminal; a script that reads their output still gets the link alone. `--help` works, `--reads 3` is understood like `--reads=3`, and `--expire` takes a date with its time and zone.
- The API's answer to a creation says when the secret expires and how many times it can be read (`expires`, `max_reads`).

### Changed

- **The API refuses a field it does not know**, and names it (`unknown_field`). It used to ignore it: `max_read` instead of `max_reads` created a secret without any limit, and `expires` instead of `expire` one that lasted a week. `expires_at` without `"expire": "custom"`, and `password` beside a `payload`, are refused for the same reason. A program that sends extra fields has to stop doing so.
- API errors name the field that is wrong, or list the lifetimes on offer.
- The API documentation starts with which tool to use, and its `curl` examples no longer show the token in the list of running commands.

### Fixed

- On a slow network, sending a secret before the page had finished loading could load it again and lose the text. The button now waits until the page is ready.
- When the connection dropped just after sending, the secret could exist without anyone having its link, and sending again created a second one. The page now tries again by itself, and sending again gives the link of the first. So do the three clients; other programs can with `idempotency_key`.

## [1.3.0] - 2026-12-28

### Added

- **Attaching files** to a secret, with or without a text, up to 50 at once. A secret needs one or the other, and the form says so. Names and content are encrypted in the browser together with the text, so the server cannot tell that there are any, and nothing is ever written as a file on it. The reader gets cleaned-up names, downloads and nothing that opens by itself, and is told that nobody could check them for viruses. One limit covers everything together, and the form says which. While files are being sent, a page shows how far it has got.

  What the pages encrypt now has a format of its own (`"v": 3`, described in the README). Existing secrets, clients and scripts that create secrets keep working. A program that reads secrets created from the pages has to ask for `v=3`. Going back to an earlier version makes the secrets created since unreadable.

- **Files from a script**: `clients/stash.php --file=report.pdf`, repeated for each one. They are encrypted on the machine that sends them. The script now writes the same format as the pages, so it needs an instance of this version; copies of the previous one keep working.
- **A larger limit, easier to set**: `max_size` goes from 2 MiB to 14 MiB, a little over 10 MiB of files. It can be written `'14M'`, or set with `STASHBIN_MAX_SIZE`. PHP's own `post_max_size` applies when it is lower. With nginx, raise `client_max_body_size` to `16m`: at the `8m` advised until now, the largest secrets are refused.
- **A number of reads** for a secret: one, a few, any number up to 100, or no limit. It replaces the "destroy after first read" box, which is now "only 1". The last read destroys the secret, each one is confirmed first, the reader is told how many are left, and so is the creator, in their list. In the API, `max_reads`; in `clients/stash.php`, `--reads=3`; `burn` still works. The database gains a column by itself. An earlier version put back on that database would no longer count: such secrets would be readable without limit.

### Fixed

- On PostgreSQL, one of the first requests after an update could fail with an error when several arrived together: those that had waited for the database to be updated updated it again, in the way of the ones being served.
- After an update, a browser could keep using the previous scripts for hours or days. Each page now names its script and styles by an address that changes with them. For the modules those load, add the `Cache-Control` lines `DEPLOYMENT.md` now gives to your web server: this update works without them, a later one may not.

## [1.2.1] - 2026-12-28

### Added

- The about page gives the installed version, with a link to its release notes. Only people signed in see it, or everyone on an open instance.

## [1.2.0] - 2026-12-28

### Added

- Signing in with a company directory, **Active Directory** or another **LDAP** server, through the `ldap` setting. Accounts open at the first sign-in, groups decide who may use StashBin and who administers it, and somebody who leaves the directory loses their sessions and API tokens. `php bin/directory.php` checks the setting, `php bin/user.php link` hands an existing account over.
- Single sign-on through **OpenID Connect** (Microsoft Entra ID, Google Workspace, Okta, Keycloak…), with the `sso` setting. Accounts open at the first sign-in, groups decide who may use StashBin and who administers it, and somebody the provider no longer vouches for is signed out. `php bin/sso.php` checks the setting.

### Fixed

- On MariaDB, MySQL and PostgreSQL, reading or deleting a secret at the moment others were being purged or cleared from the list could end in an error. In the worst case a single-use secret was destroyed without its reader receiving it.
- "My secrets" failed altogether on PHP 8.1. The tests now run on that version too.
- Reloading the page of a single-use secret lost it without a word: the browser now asks first.
- The administration page was cut short on hosts that disable `escapeshellarg()`.
- An invitation or deletion page left open too long can be sent again, instead of leaving a dead end.
- A proxy that writes the port in `X-Forwarded-For` is understood: every visitor used to share its address.
- `default_locale` accepts a regional tag: `en-US` was served in French.
- The expiry date of an API token is shown as the day that was picked, a malformed one no longer ends in an error, and a name of 100 characters is accepted whatever they are.
- On a phone, the date of a replayed access was squeezed to one letter per line.
- A payload with accents was stored up to three times larger than sent, past `max_size`.

### Security

- An API token or an invitation link created but not yet shown could appear to the next person signing in on the same browser.
- Signing in again without ticking "stay signed in" could still keep the browser signed in for 30 days, after a password change made elsewhere.

## [1.1.0] - 2026-12-27

### Added

- Storage in **PostgreSQL**: `'driver' => 'postgresql'` in `config.php`'s `db` setting. The test set is now also played against PostgreSQL and against MySQL, which was announced but never tested.
- A menu at the top of every page to choose between light, dark, and what the system says, which remains the default. The colours change in place, so nothing being typed or shown only once is lost, and the choice is kept for a year in a cookie of that browser.

### Fixed

- The menus of the top bar behave the same everywhere, the sign-in page included: a single one is open at a time, its button stands out, and it closes when the keyboard leaves it. The account menu marks the page being shown.
- The name field of a new API token no longer suggests one: "Server backup" had nothing to do with what a token does.

## [1.0.0] - 2026-12-27

### Added

- API tokens: each user creates, names, limits in time and revokes their own, from the account menu. A token creates secrets and opens nothing else; it is shown once, stored hashed, and deleted when its account is disabled. `clients/stash.php` takes one in `STASHBIN_TOKEN`. Usernames and passwords keep working.
- `DEPLOYMENT.md`: a step-by-step procedure for installing on a server, updating, backing up and restoring.
- MIT licence.
- End-to-end encryption in the browser: AES-256-GCM with a key derived by PBKDF2-SHA256 (600,000 iterations); the key travels in the URL's `#` fragment and never reaches the server.
- Secret creation restricted to authenticated users (PHP sessions, CSRF protection).
- Authentication can be disabled through `config.php`'s `auth` setting, for an open instance whose access is already restricted some other way. It remains required by default: that is the whole point of the project. Disabled, creation and deletion become available to any visitor, `login.php` redirects to the creation page which announces the open mode, and the deletion link requires nothing but its token. Nothing else moves: browser-side encryption, the hashed deletion token, CSRF protection and hardening headers are all maintained, and a dedicated test suite (`tests/noauth.test.php`, 26 tests) checks that against a genuinely open instance.
- An inventory for each creator (`secrets.php`, linked from the creation page): every secret they made, named by the identifier its link carries, with its state — never read, read *n* times, destroyed after reading, deleted, expired — the date it was created and the one it disappeared on, the log of accesses it received, and a delete button while it still lives. Secrets are not readable from that page: their key never left the browser that created them, and the server has no way of getting it back.

  Nothing on that page describes a secret's content, not even a label: the entries are told apart by their identifier and their dates. A plaintext title was written and then dropped — it made the list easier to read, at the price of the one telling piece of metadata the server would have been able to read.

  Two things do follow, and they are worth stating plainly. Secrets now carry an `owner_id`, so the server knows which account created which secret, where it used to know nothing. And every access is logged with its date, the reader's IP address as the web server saw it — never as `X-Forwarded-For` claims it, since the reader writes that header themselves — and the browser they declared, which is usually the explanation when a single-use secret is spent before its recipient opens it: a chat application preloading the link. An instance without authentication records none of it: no owner, no log, no page.

  Deleting a secret, reading a single-use one and letting one expire no longer remove the row: the ciphertext is wiped and the row stays as a headstone, so the list can say what became of it. Dates are rendered in the reader's own timezone: the server writes UTC, since it cannot know where anyone is, and the browser rewrites it — served without JavaScript, they stay readable and say they are UTC. An entry carries a badge for what guards it — single use, password — read straight out of the payload's own `pwd` flag, which is in the clear because the reader has to be told before being asked for a password. Its owner removes it for good with "remove from history", or clears the lot with a single button — expired entries pile up on their own, and taking them away one at a time is exactly the chore it looks like. Neither touches a secret that is still live. A secret nobody owns is deleted outright, as before, along with its log.

- `config.php` now holds nothing but literal values, directly editable. The environment-variable overrides — `STASHBIN_DB` for the database path, `STASHBIN_AUTH` for authentication, `STASHBIN_LOCALE` for the fallback language — are gathered in `env_overrides()` in `src/config.php`, which only applies a variable when it is set and non-empty.
- `AUTH=0 ./containers/stashbin.sh up` starts a development instance without authentication.
- Public reading by link, with an optional password mixed into key derivation.
- The password chosen at creation can be shown, through an eye at the end of the field — an icon rather than a word, which would have taken the room the field needs. A password typed once behind dots and never read back locks a secret nobody can open any more: the reader is only told that one is expected, never which. It goes back under its dots on the next click, and starts hidden and empty for the next secret.
- Configurable expiry (1 hour, 1 day, 1 week, 1 month, never) with automatic purging of expired secrets.
- A specific date and time can be chosen instead of a preset lifetime. Picking "Specific date and time…" reveals two native fields — a date, which browsers open as a calendar, and a time, which they open as a clock or a spinner. They start on today at the time it is, so that only what usually changes has to be touched, and are refreshed whenever the instant they hold has fallen behind the clock. Their value is read in the visitor's own timezone and sent as a Unix timestamp.

  The instant is refused rather than corrected when it is already past or beyond year 9999 — a secret outliving what its author asked for is the one mistake here that cannot be taken back. Two lines of defence keep a past date from being encrypted at all: the date field's own `min`, and a check in the script for the browsers that validate nothing. The instant is read in the visitor's own timezone, which is also the one the inventory displays it back in.
- Burn after first reading, preceded by a confirmation screen so the secret is not consumed by accident.
- Deletion link handed to the creator.
- Account management from the command line (`bin/user.php`: `add`, `passwd`, `del`, `list`).
- SQLite storage with no external dependency, schema created automatically.
- Storage in **MariaDB** (or MySQL) for an instance that already runs one, SQLite remaining the default and the shipped configuration. `config.php`'s `db` setting takes an array — `driver`, `host` or `socket`, `port`, `name`, `user`, `pass` — instead of a path, and every field also has an environment variable (`STASHBIN_DB_DRIVER`, `_HOST`, …) for a container where the file is mounted read-only. A bare path still means SQLite and that file: an instance happy with it has nothing to learn.

  Everything an engine spells its own way lives in one file per engine in `src/db/` — the connection, the schema, and the three fragments of SQL the queries cannot write once: reading a JSON boolean, comparing a number, and ordering rows by insertion. Adding an engine means dropping a file there, as adding a language means dropping one in `src/lang/`. `src/database.php` knows that shape and nothing about any engine in particular.

  StashBin creates its tables on first use, never the database itself: that takes a privilege an application has no business holding. They are created under a binary collation, and that is not housekeeping — identifiers are case-sensitive, and under MySQL's usual case-insensitive default `aB3` and `Ab3` would be the same secret, which is one reader served another's ciphertext.

  The whole test set is played against both engines (`./tests/run.sh --db mariadb`), which is how three things that only ever break on one of them were found: `reads` is a reserved word in MariaDB, a `LIMIT` parameter is a syntax error there as soon as PDO quotes it, which it does whenever it prepares a statement itself, and InnoDB's default isolation level made twenty simultaneous readers of a single-use secret deadlock on the access log — each holding a shared lock on the gap the next one meant to write into. The MySQL driver asks for `READ COMMITTED`, which is also the level SQLite behaves at under WAL.
- Multilingual interface: English, French and German, chosen from the browser's `Accept-Language` header, falling back to `default_locale` (`en` by default, overridable through `STASHBIN_LOCALE`): a visitor none of whose requested languages is translated gets English. `src/lang/fr.php` remains the reference language, the one a partial translation borrows its missing keys from — the two roles are distinct. A regional tag falls back to its language (`fr-CA` → `fr`). The `?lang=` parameter forces the language of a page, and a menu at the top of every page sets it; it keeps the key of a secret, and goes away while loading the page again would lose something. Adding a language means dropping a file into `src/lang/`: the code lists that directory. The choice is kept for a year in a cookie of that browser. Responses carry `Vary: Accept-Language, Cookie`.
- `clients/stash.php --encrypt` encrypts without sending, for `curl` to send a secret the server cannot read.
- `server_encryption`, off by default, lets a program send a secret in the clear and get its link back: a plain `curl` command is enough. The server encrypts it at once and keeps neither the text nor the key, but it does see that secret go by. Secrets created from the site are not concerned.
- An about page (`about.php`), linked from the foot of every page: what StashBin is for, its licence, its source code.
- Secrets can be created by a program: `POST /api.php` accepts the username and password of an account as HTTP Basic, under the same limit on failed sign-ins as the form. Nothing else opens that way. The caller encrypts, as a browser does: `clients/stash.php` is a client in one file, and `tests/vector.json` an example to check another against.
- StashBin can be installed as an application on a phone or a computer. There is a manifest and no service worker: nothing works offline, and no copy of a secret is kept on the device.
- API errors now carry a stable `code` field (`not_found`, `unauthorized`, `bad_csrf`…) beside the message, which is translated: the JavaScript compares the code, never the text.
- Automatic light/dark theme, following the system preference.
- `containers/` test bench: Apache + mod_php and nginx + PHP-FPM images, parameterised by PHP version (8.3 to 8.6), with the code mounted read-only and the SQLite database in a dedicated volume (path overridable through `STASHBIN_DB`). Both images carry `pdo_mysql` beside the built-in `pdo_sqlite`, and `DB=mariadb ./containers/stashbin.sh up` starts a MariaDB server beside the instance and points it there.
- `containers/stashbin.sh`: single driver for the test bench (`up`, `user`, `logs`, `down`, `reset`, `clean`, `list`, `test`). `clean` removes the containers, volumes and images the bench produced — and nothing else; `clean --all` adds the downloaded `php:*` base images. `user` relays `bin/user.php`'s subcommands (`add`, `passwd`, `del`, `list`) into the container, under the `www-data` identity. `test` replays the full application journey across all eight version × server combinations and fails if any of them regresses.
- Compatibility verified from PHP 8.3 to 8.6, under Apache as well as nginx: no deprecation and no warning.
- Complete test set (`tests/run.sh`): 494 tests across five suites — unit (functions in `src/`), API (business rules), security (the guarantees the README makes), open instance (behaviour without authentication, played against a second container) and browser (end-to-end cryptography and interface journeys in Chromium). The runner starts a fresh instance, plays the suites and tears everything down; its exit code is 0 if and only if everything passes. `--db mariadb` plays the same suites against a MariaDB server started beside the instance. No Composer dependency: the assertions and the HTTP client fit in `tests/lib.php`.
- The cryptography of `public/assets/js/crypto.js` is now covered: encrypt/decrypt round trips on varied texts, rejection of an altered password, key, vector or ciphertext, and checks on the announced sizes (256-bit key, 128-bit salt, 96-bit vector, 600,000 iterations).
- Security headers: strict CSP, `X-Content-Type-Options`, `Referrer-Policy`, `HttpOnly`/`SameSite` cookies.
- English `README.md` with a French translation alongside it in `README.fr.md`, kept in step by three consistency tests (identical section structure, identical announced test counts, mutual links).
- The inventory is shown fifty entries at a time (`secrets_per_page`), and asks the database for the accesses of a whole page at once instead of once per entry.
- The test suites and the test bench's journey run on GitHub for every pull request, through the same commands as locally.
- An administration, for accounts marked as administrators. **Users** disables, deletes and promotes accounts, asking for confirmation before naming an administrator or deleting anything. **Invitations** creates accounts: a new one, or a forgotten password, gets a link that works once and expires (`invitation_hours`, 72 by default), through which its owner chooses a password the administrator never learns; pending links are listed there, to be renewed or cancelled. **Status** shows versions, sizes, totals and the settings in force — read only — and checks the installation: HTTPS, document root, database, proxy, PHP limits. It suggests a cron job until one runs, with the exact line to copy, and reports one that has stopped.

  Administrators see how many secrets an account has, never which ones or who read them. The first account created is an administrator, as is the only account of an instance being updated; with several, `bin/user.php promote` names one. An open instance has no administration.
- "Stay signed in", a box on the sign-in page, unticked by default: the browser stays signed in for 30 days, even once PHP has forgotten its session. The server stores a digest of the token. Signing out, changing the password and disabling the account all put an end to it.
- **My account**, where everyone changes their own password, which closes their other sessions.
- `bin/user.php` gains `promote`, `demote`, `disable` and `enable`.
- While no account exists, the sign-in page gives the command that creates the first one instead of a form nobody could get through.
- The interface has been redrawn. A top bar holds the pages — new secret, my secrets, administration — with the account and signing out in a menu. Secrets and accounts are lists of one-line entries that unfold to their access log and their actions, so that nothing is destroyed in a single press. The administration shows what needs attention and folds the rest away.
- Choosing "Never" as the lifetime of a secret shows a warning on the creation form: its link keeps working until somebody deletes it.
- The link of a new user, or of a password reset, can be sent by email from the page that shows it, once `mail_from` names a sender: one message with an HTML and a plain-text version, in any language on offer, loading nothing from outside. It goes through PHP's own mail program, the recipient's address is not stored, and the link stays there to copy. Nothing is sent by default. The administration page says so when PHP's `mail()` function is disabled, as some hosting providers do.
- A link to a secret, or an invitation, can be handed straight to an application — messages, email — through the system's own sharing menu. The button shows only where the browser has one: phones and tablets, and some computers.
- Creating a secret, revealing one, or starting another moves the keyboard and the screen reader to what has just appeared. On a phone, the access log shows who opened a secret without scrolling sideways, and a copy the browser refuses says so and leaves the text selected.

### Fixed

- Someone who accepts an invitation is told the username to sign in with: nothing said it when the link was handed over by hand.
- Leaving or reloading the creation page with a text not yet sent asks first.
- On a phone held sideways, the language and the username are no longer cut short. After a wrong password, the keyboard starts on the password.
- The API refuses a `burn` that is neither `true` nor `false`: `"false"` used to make a single-use secret.
- A lifetime added to `expirations` shows its key rather than the name of a missing translation.
- Before a single-use secret is destroyed, its reader is told that a password will be needed. They used to learn it afterwards, and lost the secret if they did not have it at hand.
- A lost connection or a proxy's error page is reported in the reader's language instead of the browser's own words, and a secret not yet revealed can be asked for again. A session that expired while a secret was being written says to copy the text and reload.
- A link whose key is another one, or damaged after its `#`, says so. The page used to show an empty error, or nothing.
- Clearing the history asks first. On the inventory and the administration, a form left open too long says that nothing was done, and what is announced no longer comes from the address, where a link could write it.
- Sending an invitation on a host that disables `mail()` reports a failure and keeps the link on screen; it used to crash and lose it.
- A page that crashes answers in plain text, no longer with the JSON meant for the API.
- On a phone, the health page shows each level beside what it checks, in green when all is well, and the settings no longer scroll sideways.
- `bin/user.php` works where `shell_exec()` is disabled.
- The password field takes the keyboard when it appears, fields are no longer named after their buttons for a screen reader, and French punctuation stays with its word.
- Without JavaScript, two of the five pages did nothing and said nothing: the creation form's button had no effect, and the reading page announced "Loading…" for ever. Both now carry a `<noscript>` notice naming the reason — StashBin encrypts and decrypts in the browser — and "Loading…" is written by the script rather than by the HTML, so a page without one no longer promises something that will never arrive. Signing in, the inventory and its buttons work without a script, and the browser tests hold them to it.

- The interface was uncomfortable on a phone, without ever being broken. Fields inherited the 0.9rem of the label surrounding them and were rendered at 14.4px: below 16px, Safari iOS zooms the page in when a field takes focus and never zooms back out. They are now at 16px. Tap targets — buttons, the sign-out link, the "burn after reading" row — reach 44px on a touch pointer, the card no longer sits flush against the edges of a narrow screen, the text area is capped at half the viewport height so that a landscape phone still shows the submit button, and `:hover` is now behind `@media (hover: hover)`, since a tap used to leave the hovered shade stuck on the button. Five browser tests measure all this on a 360×640 screen, four of which fail against the previous stylesheet.

- The nginx configuration example for production did not set `client_max_body_size`: since nginx caps request bodies at 1 MiB by default, any secret between 1 and 2 MiB was rejected with a `413` before reaching PHP, even though `config.php` allows 2 MiB.
- The test bench's smoke journey (`containers/stashbin.sh test`) matched the API's error *messages*, which became translated: with English as the fallback, `grep 'introuvable'` no longer matched and two checks failed silently on every combination. It now matches the stable `code` field, exactly as the browser JavaScript does.
- A damaged link destroyed the single-use secret it pointed at. The page fetched the payload — which is what destroys it — before looking at the key, so a key cut short by a chat application, or a full stop glued to the end of the URL, cost the recipient the secret and showed them a bare "Error:". The key's shape, and the browser's ability to decrypt at all, are now checked before any request.
- A field sent as an array (`?id[]=x`), or a lifetime that was not a string, crashed the request with a `500`. They are now refused like any other malformed value.
- A payload holding a number JSON cannot write back (`1e999`) was answered with a `201` and stored as nothing: the secret was lost as it was created. Such a payload, or one whose fields no browser could decrypt, now gets a `400` and the code `bad_payload`. The interface never sent either.
- On a quiet instance, the ciphertext of an expired secret stayed in the database until somebody happened to create another one or open the inventory. `bin/purge.php` wipes it from a cron job.
- `bin/user.php add` reported every database error as "already exists", a read-only file included, and accepted a name with spaces around it that the sign-in form, which trims, could never match.
- Every creation, and every visit to the inventory, read the whole table of secrets to find the expired ones: 46 ms with 500 secrets of 200 KiB, and growing with each. Two indexes bring it down to a few hundredths of a millisecond.
- Drawing the inventory read every ciphertext in it, to find out which secrets had a password. That flag, which the payload carries in the clear, is now also a column — filled in for existing secrets, wiped with the payload — and an index holds everything the list displays.
- Every request went through the whole schema creation. It now takes one query to see that nothing is missing, which matters on a database reached over a network, and an update migrates under a lock: requests arriving together could each try to add the same column.
- Without PHP's `mbstring` extension, which nothing said was needed, every secret opened in a browser answered `500` — after a single-use one had been destroyed. A browser name that is not valid UTF-8 did the same on MariaDB. Neither can fail any more, and no extension beyond PDO is required.
- A command that failed on an unexpected error still exited with `0`, so a broken cron job looked like a successful one — and so did a test suite that crashed halfway.
- Deleting an account left its finished entries and its access logs in the database, where nobody could see or remove them any more.
- `bin/user.php` exits with an error when the command is unknown.
- `DB=mariadb ./containers/stashbin.sh test` played its journey in the development instance's own database, leaving there an account with a known password. It now has a database of its own, emptied for every combination.

### Security

- Plain HTTP is redirected to HTTPS as soon as the instance has been seen to answer over HTTPS, and the API refuses it (`https_required`). Every link given out is `https://`. On the health page, an instance without HTTPS is now critical.
- When the database failed during a sign-in, the password could be written to the server's log, in the trace of the error. Traces no longer carry any argument.
- An account name can no longer contain a colon, which HTTP Basic reads as the end of the name. Existing accounts keep signing in through the form.
- A secret marked "destroy after first read" could be read by everyone who asked at the same moment. It was served first and destroyed after, leaving a window as wide as a whole PHP request: twenty simultaneous readers came away with seventeen copies of a secret promised to one. It is now claimed by a conditional write whose row count decides the single winner, and a test fires twenty readers at once and counts the bodies.
- Anyone holding a link could make the database grow without bound: every call wrote an access-log row carrying 200 characters of their choosing, on spent secrets as well, since a replayed link is worth recording. The log is now capped per secret (`access_log_max`), and the inventory renders no more than that many rows however many a database already holds.
- Nothing PHP serves may be cached any more (`Cache-Control: no-store`). The API's body is the ciphertext itself, which outlived a burnt secret in the reader's own disk cache, and the inventory carries the addresses of everyone who opened a link.
- Behind a TLS-terminating proxy — the deployment the README recommends — the session cookie was not marked `Secure`, because PHP sees plain HTTP and only the proxy knows better. `trust_proxy` lets an operator declare that proxy, which also makes the access log record the reader rather than the proxy. It stays off by default: those headers are written by whoever sends the request.
- An uncaught exception reached the visitor as a stack trace naming internal paths, under a `200` — a crash read as a success, which is how the race condition above stayed invisible. Exceptions now become a `500` and a stable `internal_error` code, with the detail in the server's log.
- The deletion link now requires an authenticated session in addition to the token: a link that leaks is unusable by a third party who is not signed in.
- A secret's owner may delete it from their inventory without holding the deletion token, and only their own: ownership and the token are two separate credentials, and neither grants the other. A signed-in stranger deletes nothing that is not theirs, and erases nothing from anybody else's history.
- The nginx example for production now places `try_files $uri =404;` before `fastcgi_pass`, so that a URL shaped like `/nonexistent/x.php` cannot cause another file to be executed.
- A mistyped `auth` setting no longer opens the instance. Only `true` used to require authentication, so `1`, `'true'` or a missing key let every visitor create secrets; now only a literal `false` does.
- Behind a trusted proxy, a reader could still choose the address the access log gave them. The first entry of `X-Forwarded-For` was believed, but a proxy appends to the header it receives: that entry is whatever the client sent. The last one, written by the proxy itself, is now the one recorded.
- A handful of failed sign-ins could make the whole site unreachable, and slowed no attacker down. Each failure slept for a second, holding a PHP process: twenty sent together kept every other visitor waiting four seconds, while guesses made in parallel lost nothing. Failures are now counted — per address (`login_max_failures`) and per account (`login_max_failures_account`) over `login_window` seconds — and the ones past the limit get an immediate `429`. An IPv6 client is counted by its /64, and what is counted is a digest: people type passwords into username fields.
- The time a refusal took told existing accounts from imaginary ones: a wrong password cost a hash, an unknown name nothing. Both now cost the same, and an account still hashed at an older bcrypt cost — which answers faster than the default — is hashed again the next time it signs in.
- Changing a password left the sessions opened with the old one alive, so `bin/user.php passwd` did not put out somebody who had stolen it. A session is now tied to the password that opened it. Everybody has to sign in once after this update.
- Any page on the web could sign a visitor out by pointing at `logout.php`. Signing out is now a form carrying the CSRF token; following the address does nothing.
- Opening a deletion link was enough to delete the secret, and its token ended up in the web server's access log. On an open instance, a chat application fetching the link for a preview deleted it. The link now leads to `delete.php`, which asks before sending a `POST`, and carries the token behind the `#`, where browsers keep it to themselves. Links already handed out are redirected there. The API no longer deletes, and its `bad_delete_token` code is gone.
- Key derivation goes from 310,000 to 600,000 PBKDF2-SHA256 iterations, OWASP's current recommendation. It only matters for a secret whose link has leaked and whose password is all that is left. The count travels in each payload, so secrets already shared open as before.
- The addresses of readers were kept for as long as the entry they belong to, possibly for ever, and nobody told them. An address and its browser are now erased after `access_log_days` (90 by default) — the date and the outcome stay — and the reading page says what its creator will see.
- Passwords longer than 72 bytes are refused rather than silently cut there, as bcrypt does.
- Signing in with the old password at the very moment it was being changed could bring it back, when the stored hash also had to be renewed. The renewal now only replaces the hash it was computed from.
- The CSRF token is renewed on signing in, like the session identifier.
- IPv4 addresses written the IPv6 way (`::ffff:192.0.2.1`) shared a single count of failed sign-ins, so that one of them could lock out all the others. Each is now counted as the IPv4 address it is.
- An administrator who is demoted, disabled or deleted loses the invitation and reset links they had issued. Disabling an account ends its sessions for good and cancels its own link, instead of suspending both until it is enabled again.
- On MariaDB, the schema is no longer updated without the lock that keeps two requests from doing it together, and a single-use secret whose creator's account is being deleted can no longer be claimed twice.
