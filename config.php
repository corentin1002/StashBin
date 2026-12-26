<?php
// StashBin configuration. Every setting is a literal value: to change anything,
// write the value you want here, and nothing else.
//
// Some settings also accept an environment variable, which is indispensable in
// a container where this file is mounted read-only:
//
//   STASHBIN_DB      path to the SQLite database
//   STASHBIN_AUTH    "0", "false", "off" or "no" disable authentication;
//                    any other value requires it
//   STASHBIN_LOCALE  fallback language
//   STASHBIN_TRUST_PROXY   same spelling as STASHBIN_AUTH
//   STASHBIN_MAIL_FROM     sender of the invitations
//   STASHBIN_SERVER_ENCRYPTION   "1", "true", "on" or "yes" allow it
//
//   STASHBIN_DB_DRIVER, _HOST, _PORT, _NAME, _USER, _PASS, _SOCKET, _CHARSET
//                    the "db" setting below, one connection detail per
//                    variable; naming any of them settles its shape
//
// The variable wins over the file when it is set and non-empty. Absent, it
// changes nothing: this file decides.
return [
    // Where the secrets are stored. A path means SQLite and that file (the
    // directory must be writable by PHP): no server to run, and nothing else
    // to decide.
    //
    // An array means a database engine of your own choosing. "driver" is a
    // file name in src/db/ — "sqlite", or "mysql", which "mariadb" is another
    // name for. StashBin creates its tables on first use, but never the
    // database itself: create it, and an account allowed to write to it,
    // before starting.
    //
    //   'db' => [
    //       'driver' => 'mariadb',
    //       'host'   => '127.0.0.1',   // or 'socket' => '/run/mysqld/mysqld.sock'
    //       'port'   => 3306,
    //       'name'   => 'stashbin',
    //       'user'   => 'stashbin',
    //       'pass'   => '',
    //   ],
    //
    // Nothing else changes: what is stored stays a payload the server cannot
    // read, and the key still never leaves the browser.
    'db' => __DIR__ . '/data/stashbin.sqlite',

    // Authentication required to create and delete a secret. This is how
    // StashBin normally works.
    //
    // false opens creation to any visitor: only do this on an instance whose
    // access is already restricted some other way (internal network,
    // authenticating proxy). Everything else is unchanged — encryption still
    // happens in the browser and the server still reads nothing. Only the
    // literal false does this: any other value keeps the door shut.
    'auth' => true,

    // Whether a program calling the API may send a secret in the clear, for the
    // server to encrypt. It makes for a plain curl command, at a price: the
    // server sees that secret go by. It keeps neither the text nor the key, but
    // whoever controls the server could read it on its way. Secrets created
    // from the site are not concerned. Only the literal true allows it.
    'server_encryption' => false,

    // Maximum size of the encrypted payload accepted (in bytes).
    'max_size' => 2 * 1024 * 1024,

    // Whether a proxy standing in front of StashBin may be believed when it
    // says, through X-Forwarded-For and X-Forwarded-Proto, who the reader is
    // and whether they came over HTTPS.
    //
    // Leave this false unless a proxy you control is the only way in: those
    // headers are written by whoever sends the request, so a reader could
    // otherwise choose what the access log says about them. Set it to true
    // behind a TLS-terminating proxy — without it the session cookie is not
    // marked Secure, and every access is logged as coming from the proxy.
    //
    // Only the last address in X-Forwarded-For is read: it is the one your
    // proxy added itself. Behind two proxies in a row, have the outer one's
    // answer carried over by the inner one (nginx: the realip module).
    'trust_proxy' => false,

    // How many accesses are recorded per secret. Anyone holding a link can
    // cause a row to be written, so the log is bounded: past this many, the
    // earliest are kept and later ones are dropped.
    'access_log_max' => 100,

    // For how many days a reader's IP address and browser are kept. Past that,
    // the log still says when the secret was read, but no longer by whom. null
    // keeps them for as long as the entry stays in its creator's list.
    'access_log_days' => 90,

    // Failed sign-ins tolerated from one address, and against one account
    // whatever the address, before the next ones are turned away unread — and
    // for how long a failure counts, in seconds. The second allowance is the
    // larger one because a stranger can use it up. Behind a proxy, set
    // trust_proxy: without it every visitor shares the proxy's address, and
    // one of them failing locks all of them out.
    'login_max_failures' => 10,
    'login_max_failures_account' => 50,
    'login_window' => 900,

    // Hours an invitation, or a password reset link, stays usable.
    'invitation_hours' => 72,

    // Address invitations are sent from, such as 'stashbin@example.org'. Empty,
    // nothing is ever sent: links are copied and handed over by hand.
    //
    // Messages go through the mail program PHP is set up with (sendmail_path in
    // php.ini). The server has to be allowed to send for that domain, or they
    // end up as spam.
    'mail_from' => '',

    // Entries shown at a time in a creator's inventory.
    'secrets_per_page' => 50,

    // Lifetimes on offer (key => seconds, null = unlimited).
    'expirations' => [
        '1h'    => 3600,
        '1d'    => 86400,
        '1w'    => 604800,
        '1m'    => 2592000,
        'never' => null,
    ],
    'default_expiration' => '1w',

    // Language served when the browser requests none that is available —
    // English, for want of better, being more widely read than French. The
    // languages on offer are the files in src/lang/: adding one means dropping
    // a file there, without touching the code.
    //
    // Not to be confused with src/lang/fr.php, which remains the reference
    // file: what an incomplete translation lacks is taken from the
    // language set here, then from that file.
    'default_locale' => 'en',

    // Name of the session cookie.
    'session_name' => 'stashbin',
];
