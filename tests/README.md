# Test set

One command, one exit code: `0` if everything passes, `1` if anything fails.

```bash
./tests/run.sh
```

The runner builds the image, starts a fresh instance, creates a test account, plays the seven suites, prints a summary and tears everything down. There is nothing to set up and nothing to clean afterwards.

## Options

| Option | Effect |
|---|---|
| *(none)* | Everything, on PHP 8.4 + Apache |
| `--version 8.6` | On another PHP version (8.3 to 8.6) |
| `--server nginx` | Behind nginx + PHP-FPM rather than Apache |
| `--db mariadb` | Against a MariaDB server (or `mysql`, `postgresql`) started beside the instance, rather than SQLite |
| `--only api` | One suite: `unit`, `api`, `security`, `noauth`, `directory`, `sso` or `browser`. `--only api/reading` plays one of its files, which may count on what the files before it left behind. `--only directory/ad` plays one of the two directories. Repeat the option for several; with `--browser firefox`, for the parts of `browser` |
| `--no-browser` | Without the browser tests — faster, but leaves the cryptography without a net |
| `--browser firefox` | The browser tests alone, on Firefox, or on `webkit`, the engine of Safari. CI plays both |
| `--matrix` | PHP suites on all eight version × server combinations |
| `--keep` | Leaves the instance alive for inspection afterwards |

## What is covered

Several hundred tests across seven suites, played against SQLite, MariaDB, MySQL and PostgreSQL.

| Suite | Scope |
|---|---|
| `unit.test.php` | Functions in `src/` without going through HTTP: escaping, configuration and environment overrides, the choice of a database engine, the schema and its migration, purging expired secrets, CSRF tokens, dates in UTC and the markup that lets a browser localise them, the verdicts of the health page, the expiry instants a creator may choose, language negotiation and dictionaries |
| `api.test.php` | Business rules over HTTP: authentication, CSRF, payload validation, lifetimes preset and chosen, the rules an administrator imposes, number of reads and the readers it is promised to, deletion links, ownership, creation by a program with a token or a password, the access log and the headstones left behind, managing accounts and the health page, refused methods, error codes and the language of the response |
| `security.test.php` | The guarantees the README makes: nothing outside `public/`, hardening headers, session and fixation, hashed storage, nothing kept in a cache, one creator's inventory kept out of another's reach, sweeps that spare live secrets, the administration closed to everyone else, invitations that work once, API tokens that open nothing but creation, injection, and the fact that choosing a language opens nothing |
| `noauth.test.php` | Open instance (`auth` set to false): creation without an account, CSRF still required, deletion by the token alone, no inventory, no owner and nothing recorded about readers, and everything that does not move |
| `directory.test.php` | Signing in with a company directory, played twice, against OpenLDAP and against Samba as an Active Directory: accounts opened at the first sign-in, groups, namesakes, failures counted per person, what happens to sessions and tokens when somebody leaves, a directory that is down or badly set up, connections that are not encrypted, and what real directories hold: names with commas and accents, homonyms, people moved, renamed or created again, simultaneous sign-ins, a clock set back, a server that never answers |
| `sso.test.php` | Signing in through an OpenID Connect provider, played against Keycloak: the round trip and what may be tampered with on the way, codes stolen or used twice, namesakes, what happens to sessions and tokens when somebody is disabled or leaves a group, renewals asked for by twenty requests at once, a provider that is down, badly set up or not the right one |
| `browser.test.mjs` | Real browser: end-to-end cryptography, complete interface journeys, an attached file and what a hostile one could do to its reader, the QR code of a link read back from a screenshot, the creator's inventory as they see it, its badges and its dates in the reader's own timezone, an expiry picked by hand, the form of an instance that imposes rules, the interface served in the browser's language, the light and dark themes, the menus of the top bar, the layout on a phone-sized screen, an invitation followed to the end, what a visitor without JavaScript is told, and what `clients/stash.py` and `clients/stash.ps1` send, opened in the browser |

Each suite is a short file that sets the scene, then loads the files of the directory of the same name — `tests/api/reading.php`, `tests/browser/phone.mjs` — one subject each. They share its variables and its instance, and run in the order it lists them: a new file has to be added there, and the suite stops if one is not.

The PHP tests run **inside the application container**, under the `www-data` identity. They can therefore compare the HTTP response with what is actually written to the database — that is how we check that a deletion token really is stored hashed, or that a payload is never decrypted server-side.

`--db` starts a database server on the test network and points the instance at it; each suite gets an empty database, as each gets an empty volume otherwise. The suites reached through HTTP then read the engine the instance really runs on, so their SQL is written to be understood by all of them — that is where the differences between engines show up, and every one of them found so far was found this way. `unit.test.php` is the exception: it drops those variables and keeps a SQLite file of its own, because half of what it asserts is read through `PRAGMA`. What is engine-independent in it — the shape of the `db` setting, the driver files in `src/db/`, the SQL fragments they hand out — is checked without any database at all.

`noauth.test.php` needs a server started with `STASHBIN_AUTH=0`: the setting is read at startup, there is no hot switch. The runner therefore replaces the instance for the duration of that suite, then starts an ordinary one again for the browser tests. In `--matrix` mode the suite is replayed on all eight combinations: the environment-variable override goes through mod_php on one side and PHP-FPM on the other, which is not the same path.

`directory.test.php` starts a directory beside the instance, from `tests/directory/`: OpenLDAP, then Samba as a domain controller. Each makes its own certificate authority, so the connection is verified as it would be in a company. The tests sign in to it as its administrator, to hire, dismiss and rename people. What neither shows is how Windows Server itself behaves.

`sso.test.php` starts Keycloak in the same way, with the company described in `tests/sso/realm.json`. Its certificate comes from an authority of its own too. The tests fill in Keycloak's sign-in form as a browser would, and act on people through its administration API. Microsoft Entra ID, Google and Okta are not tried.

The browser tests drive Chromium against the real application, or Firefox and WebKit with `--browser`. One test needs Chromium's own tools (`chromiumTest()`), and is named as skipped elsewhere. WebKit here is a build for Linux: it shares its engine with Safari, not everything around it, such as the way an iPhone saves a file. They cover the part nothing else exercises: `deriveKey` from `public/assets/js/crypto.js`, `seal` and `open` from `content.js`, called directly in the page, then the complete journeys — creation, reading back, password, burn after reading, deletion link, and the whole journey replayed in an English-speaking browser.

`rules.mjs` visits a second instance on the same database, which the runner starts on port 8098 with a longest lifetime and a highest number of reads; `open.mjs`, one without authentication on port 8097; `signing-in.mjs`, one connected to OpenLDAP on port 8096.

`scenarios.mjs` tells **stories of people at work**: an employee invited on their first day, a colleague who scans the code and mistypes the password, a secret sent to the wrong person, somebody disabled while writing. Each person has a browser of their own, and the tests only use what is written on the screen, labels, buttons and messages, never one of our identifiers. A label that stops saying what it does fails there. They are robots all the same: whether somebody understands the page at first sight takes a person to find out.

Another group opens a **phone-sized context** (360×640, touch, then 667×375 for landscape). The server sends the same HTML to every client: everything that makes the interface usable on a phone lives in the stylesheet, and no other suite would notice it breaking. What is asserted is what a visitor would suffer from — a page wider than the screen, a field under 16px that makes Safari iOS zoom in on focus and never zoom back out, a target too small for a fingertip, a text area that swallows a landscape screen — never a CSS declaration.

The language is **set explicitly on both sides**: the Chromium context through `locale: 'fr-FR'`, the HTTP client of `lib.php` through an `Accept-Language: fr` header on every request. The interface now follows the language requested, and the server's fallback serves English — leaving the language to chance would make every label the tests assert unpredictable.

To test the fallback itself, build a silent client: `new Http($base, language: null)` sends no language header at all. Tests that check a translation additionally open their own Chromium context, without a session, otherwise `login.php` would redirect to the creation page.

## On GitHub

`.github/workflows/tests.yml` plays these suites on every pull request — SQLite, MariaDB, MySQL, PostgreSQL, nginx, and PHP 8.3, 8.5 and 8.6, the others being on 8.4 — along with the test bench's own journey (`containers/stashbin.sh test`) on SQLite, MariaDB and PostgreSQL, which the runner does not cover.

A job on Windows plays `tests/clients/session.ps1` under Windows PowerShell 5.1 and PowerShell 7: the first encrypts through Windows itself, which nothing on Linux can show. It once could not even read the script, which PowerShell 7 accepted.

`main` only accepts a merge once all of these jobs pass. Renaming or adding one means updating that rule, in the branch settings on GitHub: a required job that no longer exists blocks every merge.

## Two design points

**The browser shares the application container's network namespace.** `crypto.subtle` only exists in a "secure context": HTTPS, or a loopback origin. By serving the application on `127.0.0.1` from the browser's point of view, we get a secure context without making a certificate or passing Chromium a bypass flag. It is also the concrete demonstration that **HTTPS is not advice but a condition of operation**: without a secure context, StashBin cannot encrypt anything at all.

**Playwright's npm package is installed in a derived image.** The official image ships the browsers but not the module that drives them; `tests/Containerfile.browser` adds it once and for all, so that no run depends on the network. It also holds what `clients/stash.py` and `clients/stash.ps1` run on, Python's `cryptography` and PowerShell. `tests/vector.json`, `vector-files.json` and `vector-qr.json` are the worked examples that keep the pages, the server and the three clients in agreement, to the byte.

## Writing a test

The PHP files use `tests/lib.php`, a small foundation — neither Composer nor PHPUnit, in keeping with the project's stance.

```php
group('What I am checking');

test('the description reads like a sentence', function () use ($http, $token) {
    $res = $http->createSecret(['expire' => '1h'], $token);
    assert_eq(201, $res->status, 'creation accepted');
});
```

Available assertions: `assert_true`, `assert_eq`, `assert_contains`, `assert_not_contains`, `assert_matches`, `assert_throws`. Each takes as its last argument a description of what is expected, reproduced verbatim in the failure message.

`Http` handles session cookies: `login()`, `csrfToken()`, `createSecret()`, `get()`, `post()`, and `request()` with the `rawPath: true` option so the server sees `..` without curl resolving it.

## Checking that the test set is worth anything

A test set that never fails proves nothing. This one is validated by mutation: the code is broken in one place — a CSRF check removed, a single-use secret not destroyed, a token stored in the clear, a key missing from a translation — and at least one test has to notice. Every fix and every feature goes through it.

It has caught the tests as well as the code: a suite that crashed outright once exited with `0`, and counted as passed.

It is worth repeating the exercise after adding a feature: break it deliberately and check that at least one test notices.
