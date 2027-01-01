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
//   STASHBIN_MAX_SIZE      size limit, spelled as in "max_size" below
//   STASHBIN_TRUST_PROXY   same spelling as STASHBIN_AUTH
//   STASHBIN_PUBLIC_URL    the setting of the same name below
//   STASHBIN_MAIL_FROM     sender of the invitations
//   STASHBIN_API, STASHBIN_SERVER_ENCRYPTION
//                    "1", "true", "on" or "yes" allow it
//   STASHBIN_MAX_LIFETIME, STASHBIN_MAX_READS
//                    the settings of the same names below
//
//   STASHBIN_DB_DRIVER, _HOST, _PORT, _NAME, _USER, _PASS, _SOCKET, _CHARSET
//                    the "db" setting below, one connection detail per
//                    variable; naming any of them settles its shape
//
//   STASHBIN_LDAP_URI, _TYPE, _STARTTLS, _CA, _BASE, _BIND_DN, _BIND_PASS,
//   _GROUP, _ADMIN_GROUP, _FILTER, _MAX_FAILURES, _LOCKOUT_RESET, _RECHECK, _GRACE
//                    the "ldap" setting below, in the same way
//
//   STASHBIN_SSO_ISSUER, _CLIENT_ID, _CLIENT_SECRET, _LABEL, _GROUP,
//   _ADMIN_GROUP, _GROUPS_CLAIM, _NAME, _CA, _SCOPE, _OFFLINE, _RECHECK, _GRACE
//                    the "sso" setting below, in the same way
//
// The variable wins over the file when it is set and non-empty. Absent, it
// changes nothing: this file decides.
return [
    // Where the secrets are stored. A path means SQLite and that file (the
    // directory must be writable by PHP): no server to run, and nothing else
    // to decide.
    //
    // An array means a database engine of your own choosing: "driver" is
    // "mariadb", "mysql" or "postgresql". StashBin creates its tables on first
    // use, but never the database itself: create it, and an account allowed to
    // write to it, before starting.
    //
    //   'db' => [
    //       'driver' => 'mariadb',
    //       'host'   => '127.0.0.1',   // or 'socket' => '/run/mysqld/mysqld.sock'
    //       'port'   => 3306,          // 5432 for PostgreSQL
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

    // The company's directory, whose people sign in with the password they
    // already have. null: only the accounts created here.
    //
    //   'ldap' => [
    //       'type'        => 'ad',     // Active Directory; 'ldap' for any other
    //       'uri'         => 'ldaps://dc1.example.org ldaps://dc2.example.org',
    //       'ca'          => '/etc/ssl/certs/company-ca.pem',
    //       'base'        => 'DC=example,DC=org',
    //       'bind_dn'     => 'CN=stashbin,OU=Services,DC=example,DC=org',
    //       'bind_pass'   => '',
    //       'group'       => 'CN=StashBin,OU=Groups,DC=example,DC=org',
    //       'admin_group' => 'CN=StashBin admins,OU=Groups,DC=example,DC=org',
    //   ],
    //
    // The connection has to be encrypted: "ldaps://", or "ldap://" along with
    // 'starttls' => true. "ca" is the authority that signed the certificate of
    // the server, when this machine does not know it already.
    //
    // bind_dn is an account that can read the directory and do nothing else. It
    // finds people, and checks every 'recheck' seconds (900) that those who are
    // signed in still belong there. When the directory does not answer, they
    // stay signed in for 'grace' seconds (86400) at most.
    //
    // Without "group", everybody in the directory may create secrets. Without
    // "admin_group", administrators are named from the users page.
    //
    // 'max_failures' (4) is how many wrong passwords one person may send before
    // StashBin stops asking, and 'lockout_reset' (30) the minutes without a failure
    // after which the directory forgets those it counted. Keep the first below
    // what locks an account there, and the second no shorter than what is set
    // there ("Reset account lockout counter after"): a stranger could otherwise
    // lock people out of their own computers. The wait is the product of the two.
    //
    // Keep an administrator created here: they get in when the directory is down.
    // "php bin/directory.php" tells whether all this works.
    'ldap' => null,

    // Signing in with the company's own page, through OpenID Connect: Microsoft
    // Entra ID, Google Workspace, Okta, Keycloak… null: no such button.
    //
    //   'sso' => [
    //       'issuer'        => 'https://login.microsoftonline.com/<tenant id>/v2.0',
    //       'client_id'     => '',
    //       'client_secret' => '',
    //       'label'         => 'Microsoft',   // "Sign in with Microsoft"
    //       'group'         => '',
    //       'admin_group'   => '',
    //   ],
    //
    // Declare StashBin there as a web application, with this return address:
    // https://<this site>/sso.php
    //
    // "issuer" has to be your company's own address: one shared by all, such as
    // Entra ID's "common", would let anybody in, and is refused.
    //
    // "group" and "admin_group" are what the provider puts in its "groups"
    // claim: with Entra ID the object ID of a group, not its name. Google has no
    // groups and answers for every Google account in the world, so "group" is required:
    // 'groups_claim' => 'hd', 'group' => 'example.com', with your Workspace domain.
    //
    // 'recheck' and 'grace' mean what they do above. To ask again without the
    // person being there, StashBin requests "offline access"; add
    // 'offline' => false if the provider does not allow it.
    'sso' => null,

    // Whether programs may create secrets, with a token or with the username and
    // password of an account. Closed, those already given a token are refused too.
    // The site is not concerned. Only the literal true opens it.
    'api' => false,

    // Whether a program calling the API may send a secret in the clear, for the
    // server to encrypt. It makes for a plain curl command, at a price: the
    // server sees that secret go by. It keeps neither the text nor the key, but
    // whoever controls the server could read it on its way. Secrets created
    // from the site are not concerned. Only the literal true allows it.
    'server_encryption' => false,

    // The largest secret accepted, text and files together: a number of bytes, or
    // '14M'. It counts what is sent, a third more than the files themselves: 14M
    // is a little over 10 MiB of files. They are kept in the database, which
    // grows by as much.
    //
    // PHP and the web server have limits of their own: post_max_size in php.ini
    // (8M unless changed), which wins when it is lower, and client_max_body_size
    // in nginx.
    'max_size' => '14M',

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
    // proxy added itself. DEPLOYMENT.md shows what the proxy has to send, and
    // what changes with two of them in a row.
    'trust_proxy' => false,

    // The address visitors use, such as 'https://example.org/stash/'. Empty: read
    // off each request. Only needed when that gives a wrong one, behind a proxy
    // that adds a folder, or does not pass the name on: the links the server
    // writes itself, for a program or single sign-on, would lead nowhere.
    'public_url' => '',

    // How many accesses are recorded per secret. Anyone holding a link can
    // cause a row to be written, so the log is bounded: past this many, the
    // earliest are kept and later ones are dropped.
    'access_log_max' => 100,

    // For how many days a reader's IP address and browser are kept. Past that,
    // the log still says when the secret was read, but no longer by whom. null
    // keeps them for as long as the entry stays in its creator's list.
    'access_log_days' => 90,

    // Failed sign-ins tolerated before the next ones are turned away unread: on one
    // account from one address, from one address whatever the account, and on one
    // account whatever the address — and for how long a failure counts, in seconds.
    // An office often shares a single address: raise the second for a large one.
    // Behind a proxy, set trust_proxy: without it every visitor shares the proxy's
    // address, and a few of them failing lock all of them out.
    'login_max_failures' => 10,
    'login_max_failures_address' => 50,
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

    // Lifetimes on offer (key => seconds). To offer one without an end, add
    // 'never' => null: such a secret stays readable until somebody deletes it, and
    // outlives the account of whoever created it.
    'expirations' => [
        '1h'    => 3600,
        '1d'    => 86400,
        '1w'    => 604800,
        '1m'    => 2592000,
    ],
    'default_expiration' => '1w',

    // How many times a secret can be read, as the form offers it to start with: 1 for
    // a single time, null for no limit. Whoever creates the secret can change it. A
    // program says what it wants: without "burn" or "max_reads", there is no limit.
    'default_reads' => 1,

    // Rules every new secret has to follow, whether it is created from the site
    // or by a program. The form only offers what they allow, and the server
    // refuses the rest. Secrets created before are left as they are. A value
    // that makes no sense stops creation until it is corrected.
    //
    // The longest a secret may last, in seconds: 604800 is a week. The lifetimes
    // above that go past it, "never" included, are no longer on offer. null:
    // no such rule.
    'max_lifetime' => null,

    // How many times a secret may be read at most, from 1 to 100. With 1, every
    // secret is destroyed as soon as it is read. null: no such rule.
    'max_reads' => null,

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
