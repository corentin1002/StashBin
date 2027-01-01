# Contributing

*[← README](README.md)*

StashBin shares secrets that are encrypted from one browser to another. It is plain PHP and JavaScript: **no framework, no Composer, no build step**. That is a choice, please do not add any.

To find your way in the code, read [docs/STRUCTURE.md](docs/STRUCTURE.md). To report a security problem, read [SECURITY.md](SECURITY.md).

## Proposing a change

1. Branch off `main`. Nothing is committed to it directly.
2. Every change of behaviour comes with a test. Once it passes, break the feature on purpose: at least one test must notice.
3. `./tests/run.sh` must pass. For anything that touches storage, also run it with `--db mariadb`, `--db mysql` and `--db postgresql`; for anything that touches a page, with `--browser firefox` and `--browser webkit`. See [tests/README.md](tests/README.md).
4. Update the documents, in both languages, in the same commit.

The name of a test reads as a sentence and says what is expected: "an anonymous visitor cannot create a secret (401)", not "test creation 401".

## What StashBin promises

Breaking one of these is a bug, whatever the reason. Each section names the tests that hold it.

### What the server never knows

Held by `tests/security/`, `tests/browser/crypto.mjs`.

- **The server never sees the text, the key or the password.** It stores an opaque payload and gives it back unchanged. It never decrypts anything. The one exception is `server_encryption`, below.
- **The key lives in the `#` of the address**, which browsers do not send. Never in the query, a cookie or a header.
- **Nothing describes what a secret contains**, not even a label. The list knows an identifier, dates, accesses, reads left, and two flags: single use, and password. The second (`pwd`) repeats what the payload says in the clear, and goes with it: whatever empties `payload` sets `pwd` to zero. Titles existed once and were removed: they were the only telling thing a server could read.
- **All our pages write the same format** (`"v": 3`, `content.js`), with files or without, and so do the clients, so that the server cannot tell.
- **Attached files are never uploads.** They travel in the payload; nothing is written to disk, and `$_FILES` is used nowhere. Anybody with an account can craft a payload, so everything is checked when it is read, the name first (`safeName()`). A file is offered as a download, as `application/octet-stream`, never displayed, not even an image.
- **The installed application has no service worker and is no share target.** The first would be a place to keep a secret; the second would send the text to the server in the clear.

### Creating, reading, deleting

Held by `tests/api/`, `tests/browser/reading.mjs`.

- **Creating takes an account, reading takes the link.** Deleting takes an open session **and** either the deletion token or ownership of the secret. Neither stands in for the other. `'auth' => false` opens creation and deletion to everybody; it is never the default, and all other promises hold.
- **The deletion token is stored hashed**, travels in the `#`, and only reaches the server in the `POST` of the button. **No `GET` ever deletes anything**: link previews send those.
- **A single-use secret is claimed, not checked.** `claim_burned()` writes under a condition and counts the rows changed: nothing else in a request is atomic. Serving and then destroying once let seventeen of twenty simultaneous readers have a copy. Never put a check before serving in its place. Counted reads go the same way (`claim_read()`, `reads_left`), and the last one goes through `claim_burned()`. A single read is `burn = 1` with `reads_left` at `NULL`. In an answer, `burn` means "this read destroys it".
- **An answer that got lost can be asked for again**, by the same page and for ten minutes (`src/reading.php`). The page draws a token (`X-Reading`, kept in `history.state`), and the write that claims the secret records its hash. The page says when it has shown the secret (`POST api.php?done=1`). `resumes_reading()` checks the deadline **when reading**; the purge only cleans up. Asking again is not another read: no count, no line in the log. A finished secret may therefore still have a payload: whatever deletes, expires or purges must erase it too.
- **Without the whole link, nothing is read or destroyed.** The page sends `link_proof`, a hash of the key, in `X-Link-Proof`, never in the address. The server keeps a hash of it and decides with `opens_link()` **before** `claim_burned()`. It covers the key only, never the password, which could be guessed. A secret created without a proof asks for none. Never tell a reader which one was expected.
- **An expired secret is never readable, but is not erased on the word of a clock that jumped** (`clock_trusted()`): whatever destroys because of a date goes through it.
- **A full disk is refused before it is full** (`enough_room()`): erasing writes as much as the secret erased, so without a reserve nobody could make room.
- **The administrator's rules apply to every creation** (`src/rules.php`), and `api.php` decides; the form only shows them. What falls outside is refused, never brought within the limit. A rule that makes no sense stops creation. **A rule may only cover what the server sees for itself**: a mandatory password would have to be taken on trust, and a rule that can be bypassed is not one.

### Accounts

Held by `tests/security/`, `tests/api/accounts.php`, `tests/browser/administration.mjs`.

- **Lists are kept apart.** Ownership is part of the SQL query, not checked before it.
- **An administrator manages accounts, not secrets**: totals, never an identifier, a date or a reader. No setting can be changed from the interface. Nobody acts on their own account in `users.php`, which is what guarantees that an administrator remains, as long as `manage_account()` writes, and so locks, before it checks. An open instance has no administration.
- **An invitation is like a deletion token**: hashed, in the `#`, used once by a conditional write, shown once. The email leaves from the page that shows the link, which alone knows the token; the recipient's address is not recorded. It carries who issued it (`invite_by`), who must still be an administrator when it is used (`still_administrator()`). Demoting, disabling or deleting them cancels the links they issued. Links are only issued through `invite_account()`.
- **Disabling an account closes its sessions for good**: `session_epoch` is part of the session's fingerprint, and goes up each time. Every change to an account goes through `change_account()`, for the interface and `bin/user.php` alike.
- **What somebody leaves behind is decided before they go**: deleting keeps their secrets readable or destroys them, and the page says how many.
- **Failed sign-ins are counted three times** (`login_buckets()`): per account and address, per address, per account. Keep all three: the address alone shut a whole office out, and not counting it lets one machine try a password on a thousand people.
- **The server's log says who did what to an account** (`log_event()`), never anything about a secret, and never a name that belongs to no account: people type their password there.
- **Another site can neither sign somebody in here nor set our cookies** (`own_cookie()`, `__Host-` over HTTPS). It would otherwise receive the secrets they create.
- **A name is recognised whatever its capitals** (`known_username()`), except when two older accounts differ by nothing else.
- **"Stay signed in" is a token like the others**: hashed, unticked by default, 30 days. It carries the session's fingerprint, so whatever closes the sessions closes it too.

### Programs

Held by `tests/api/basic.php`, `tests/api/tokens.php`, `tests/unit/creation.php`, `tests/browser/clients.mjs`.

- **The API is closed by default**, and a missing setting means closed. `api_closed` is answered before looking at who is asking, or it would be a place to try passwords.
- **A program can only create secrets.** A token is good for the `POST` of `api.php` and nothing else, shown once, stored hashed. Administrators do not see the tokens of others. Disabling the account deletes them.
- **`server_encryption` is the one exception to the first promise**, and off by default. The server encrypts the text and forgets it; neither text nor key is ever written, not even to a temporary file, hence the limit of 8 KiB, below which PHP keeps a request in memory. It is closed to our own pages.
- **A program is recognised by the absence of `X-CSRF-Token`, and has to announce JSON**, which a browser does not send to another site without asking.
- **A field the API does not know is refused by name** (`CREATION_FIELDS`): `max_read` instead of `max_reads` once created a secret without a limit.
- **Sending a creation again creates nothing more** (`idempotency_key`, `create_once()`). The identifier and the deletion token are worked out from the key by a hash, so that nobody chooses an identifier. The insertion decides, not a check before it. The key is worth the deletion token: it goes in no log and no database.
- **The order of the checks is the security** (`src/creation.php`).
- **The three clients and the pages write the same thing**, held together by `tests/vector*.json`. A new feature of the pages goes to the API, the three clients and their documentation in the same pull request.

### The company: directory and single sign-on

Held by `tests/directory.test.php`, `tests/sso.test.php`.

- **The directory says who comes in, never what is written.** Its password is not recorded and only leaves over an encrypted connection whose certificate was checked; no setting relaxes that.
- **An account created here keeps its name.** The directory is never asked about it.
- **Whoever left is out.** Every session and token goes through `still_welcome()`. `suspend_access()` (the access ended) and `close_access()` (no longer in the group) both stop tokens without deleting them, and only the second takes administrator rights away.
- **"I do not know" is never an answer** (`DirectoryUnavailable`): neither let in, nor throw everybody out. A group that shows no member is a mistake in the settings. Only a failure to connect (`reach()`) makes us stop asking for a minute: anything a stranger can cause would shut the door on everybody. An incomplete record (`RecordUnclear`) concerns one person.
- **Answers do not tell who exists.** An unknown name is counted like a known one, and an enormous password goes the way of a wrong one.
- **Strangers must not lock Windows accounts.** Failures are counted per person, below the directory's own limit, over `ldap_failure_window()`.
- **The provider is believed for its connection, not its signature.** An ID token is only accepted because it comes straight from the provider over checked HTTPS: one that came through the browser must never reach `sso_claims()`. `state`, `nonce` and PKCE tie the answer to this browser and this attempt.
- **People are recognised by `iss` and `sub`**, never by their name or email.
- **An error about us** (`invalid_client`) closes nobody's access. The renewal token is encrypted with the `client_secret`, and one request at a time uses it.

### Running

- **The document root is `public/`.** Nothing else may be served.
- **HTTPS is a condition, not a refinement**: browsers only offer `crypto.subtle` there, or on a loopback address. `require_https()` redirects once the instance was seen over HTTPS, and only a signed-in administrator can record that (`note_https()`): behind a proxy that lets the header through, one request by anybody made the site unreachable.
- **The storage engine can change, the promise cannot.** Identifiers stay case-sensitive, or `aB3` and `Ab3` would be the same secret. StashBin creates its tables, never the database.

## Conventions

- Everything published is in English: comments, tests, messages, commits, branches, documents. The exceptions are the `.fr.md` files and `CLAUDE.md`.
- The README, `DEPLOYMENT` and `docs/` exist in English and French, and the English prevails. Change both in the same commit: a test compares their sections and commands. A thing is written in one place; the others point to it.
- No text of the interface in the code: it goes through `t()` and lives in `src/lang/`, where `fr.php` is the reference. `default_locale` is something else: the language served when nothing matches.
- A comment says what the code cannot show. It does not repeat the next line.
- `declare(strict_types=1);` in every PHP file that runs code. Prepared statements everywhere.
- A page holds neither SQL nor a business rule: it reads the request, calls `src/`, and displays. A function goes in the file of its domain, never in `bootstrap.php`. A file past about 300 lines is split by subject.
- The interface reuses a few pieces: `topbar()`, `.card`, `.stack`, `.list`, `.row`, `<details>`. One solid button per page. Nothing irreversible happens at a single press. Colours are variables of `style.css`, with their dark values in `dark.css`.
- JavaScript is ES modules. `crypto.js` imports nothing and does not touch the page.
- The change log follows [Keep a Changelog](https://keepachangelog.com). Dating a version also means changing `STASHBIN_VERSION`.

## Traps

Each of these cost somebody time once.

### Databases

- **Finish what you read before you write.** A `fetch()` without `closeCursor()` holds a read transaction, and the next write fails with "database is locked", which `busy_timeout` does not retry.
- **SQLite compares by storage class**: `COUNT(*) < ?` with `100` bound as text is always true. Write it with `sql('integer', '?')`. Comparing with a column is safe.
- **SQLite goes through the payload to reach the columns behind it.** A query over `pastes` needs a covering index; a column added to the list is added to `pastes_by_owner`.
- **`json_extract()` fails on an empty string**, which is what a finished secret holds. Guard it with `CASE WHEN json_valid(payload)`.
- **The schema is only migrated when `schema_ready()` does not recognise it.** It asks for what the migration adds last. Add yours before, and have it ask for it, or existing databases never get it while every test on a new one passes.
- **Engines differ in fragments, not in dialects**: `sql()` gives `integer` and `sequence`. Nothing from a request may go in there.
- **`reads` is a reserved word** of MariaDB and MySQL.
- **InnoDB is asked for `READ COMMITTED`.** Its default locks ranges that reading goes through, and two readers of one secret block each other, reported as error 1467.
- **MariaDB and MySQL may cancel a transaction** that met another (1213, 1020). `atomically()` plays it again, so what it is given may run several times and must only talk to the database.
- **`PDO::ATTR_EMULATE_PREPARES` is off** for MySQL: a quoted `LIMIT` is a syntax error, and `api.php` relies on native integers to compare `expires`.
- **MySQL's `JSON_EXTRACT()` gives JSON**: a boolean comes back as the text `true`.
- **PostgreSQL refuses what others merely do not find**: text that is not UTF-8, a number too large. It also cuts at a NUL byte. Check what a visitor typed before the query (`valid_paste_id()`).
- **Recognise a duplicate with `is_duplicate()`**, and never inside `atomically()`: PostgreSQL condemns the whole transaction.
- **`created` is in seconds.** Two secrets of the same second need a second criterion to be in order.
- **The database has to exist before the start**; the tables do not.

### PHP and web servers

- **In a container, run the command line as `www-data`** (`./containers/stashbin.sh user`), or `root` owns the database, and only creating a secret fails.
- **Apache needs `AllowOverride None`** on a read-only mount, or it answers `403` everywhere.
- **nginx limits requests to 1 MiB** unless told otherwise, and PHP to `post_max_size`. Ask `max_size()`, never `config()['max_size']`.
- **From PHP 8.4, bcrypt costs 12 instead of 10.** `verify_credentials()` hashes older passwords again: a cheaper hash answers faster than an unknown account, which tells that the account exists.
- **A stack trace holds the arguments, hence the passwords.** `bootstrap.php` sets `zend.exception_ignore_args`.
- **An uncaught exception used to come out with status 200.** Keep `set_exception_handler()`.
- **opcache looks at files again every 2 seconds.** Wait a few seconds between breaking something and testing it.
- **Active Directory cuts a name at a NUL byte**, and many LDAP servers answer "success" to an empty password, which is an anonymous connection. Both are turned away before anything is sent.
- **The single sign-on button is a link, not a form**: `form-action 'self'` also covers redirects.
- **Keycloak refuses the whole sign-in** when somebody has no right to offline access: hence `'offline' => false`.

### Pages and browsers

- **Compare the `code` of an API error, never its message**, which is translated.
- **The CSP forbids inline scripts.** Text for JavaScript travels in `data-i18n` on `<body>` (`client_strings()`). Do not relax the CSP.
- **Changing the language loads the page again; changing the theme does not.** `languages.js` copies the `#`. A page that would lose something says `languages: false`. `scheme_media()` and `theme.js` apply the same rule, and change together.
- **Every page with the top bar loads a script that imports `languages.js` and `theme.js`.** What must hold without a script is held by the HTML: `<details name="menu">`.
- **Browsers keep our scripts without asking**, unless the web server says `no-cache`. `asset()` gives a page's script an address that follows the file, but not the modules it imports. A page of today may run with a module of yesterday: an incompatible change takes a new file name, and a new format a higher `v`, which `api.php` answers with `409 outdated_page` **before** `claim_burned()`.
- **Most pages work without JavaScript**: all but `index.php`, `view.php`, `delete.php` and `invite.php`, which say so in a `<noscript>`. "Loading…" is written by the script.
- **Times are written in UTC and localised by the browser** (`time_tag()`, `common.js`).
- **`view.php` asks for `?meta` first.** The log records that only when the secret is gone, or it would say "opened" for a secret nobody saw.
- **A browser may write what is typed to its disk**, unless the form **and** the fields a script fills have `autocomplete="off"`.
- **A "Copy" or "Show" button is named after its field**: `getByLabel()` finds both, `getByRole('textbox')` does not.
- **HTML validation prevents `submit` altogether.** To test our own check, set `form.noValidate = true`.
- **A single read is the form's default, not the API's**: yesterday's scripts must keep doing what they did.
- **Expiry has two fields**, `date` and `time`: Firefox gives no clock to `datetime-local`.

### Tests and clients

- **Browser tests share the network of the application's container**, to have a `127.0.0.1` address and so a secure context. Set `locale` in every context. No `newCDPSession()` or named permission outside `chromiumTest()`. Resizing an `isMobile` page hangs Firefox.
- **A setting read at start-up is tested with `with_instance()`**, a race with `at_once()`. For browsers, `tests/run.sh` starts three more instances.
- **Looking for PHP source in an answer proves nothing**: the server runs it. Ask for an error status.
- **No `curl … | grep -q` under `pipefail`**: `grep` closes the pipe, and `curl` fails.
- **Commit before you break something on purpose**: `git checkout` goes back to the last commit, not to a minute ago.
- **PowerShell 5.1 does not read all that 7 does**, and `stash.ps1` stays in ASCII. Only the Windows job of the CI can tell.
- **`openssl enc` refuses AES-GCM, the library does not**: without `cryptography`, `stash.py` calls `libcrypto`, except on macOS, which kills the program.
