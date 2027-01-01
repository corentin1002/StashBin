<?php
// Asking the company's directory, Active Directory or another LDAP server, who
// somebody is. Nothing here knows about our accounts: see src/company.php.
declare(strict_types=1);

// The directory could not answer, or its settings are wrong. Never to be taken
// for an answer: "I do not know" must neither let anybody in nor throw them out.
class DirectoryUnavailable extends RuntimeException
{
}

// Nobody answered at all.
class DirectoryUnreachable extends DirectoryUnavailable
{
}

// The answer makes no sense for this person alone: the others are not concerned.
class RecordUnclear extends DirectoryUnavailable
{
}

// How long a server has to accept a connection, in seconds.
const LDAP_PATIENCE = 2;

// What each kind of directory calls things. Any of it can be given in the "ldap"
// setting instead.
//
//   filter  who counts as a person, asked again at every check: this is where
//           a disabled account stops being one
//   login   what can be typed to sign in
//   name    what the account is called here
//   id      what never changes, whatever becomes of the name
//   stamp   moves when the password does
//   member  the condition a group meets when it contains somebody
const LDAP_KINDS = [
    'ad' => [
        'filter' => '(&(objectCategory=person)(objectClass=user)(!(userAccountControl:1.2.840.113556.1.4.803:=2)))',
        'login'  => ['sAMAccountName', 'userPrincipalName'],
        'name'   => 'sAMAccountName',
        'id'     => 'objectGUID',
        'stamp'  => 'pwdLastSet',
        // Through groups inside groups, which is how they are used there.
        'member' => '(member:1.2.840.113556.1.4.1941:={dn})',
    ],
    'ldap' => [
        'filter' => '(objectClass=person)',
        'login'  => ['uid'],
        'name'   => 'uid',
        'id'     => 'entryUUID',
        'stamp'  => 'pwdChangedTime',
        'member' => '(|(member={dn})(uniqueMember={dn})(memberUid={name}))',
    ],
];

// The "ldap" setting, completed; null when there is no directory.
function ldap_settings(array $config): ?array
{
    $given = $config['ldap'] ?? null;
    if (!is_array($given) || trim((string) ($given['uri'] ?? '')) === '') {
        return null;
    }
    $given['type'] = strtolower((string) ($given['type'] ?? 'ad'));
    return $given + (LDAP_KINDS[$given['type']] ?? []) + [
        'starttls' => false,
        'ca' => '',
        'base' => '',
        'bind_dn' => '',
        'bind_pass' => '',
        'group' => '',
        'admin_group' => '',
        'max_failures' => 4,
        'lockout_reset' => 30,
        'recheck' => 900,
        'grace' => 86400,
    ];
}

// How long a wrong password counts against somebody, in seconds. The directory
// does not count over a sliding window: it starts again from zero once
// "lockout_reset" minutes have gone by without a failure. With as many of those
// as there are failures allowed, one failure more always comes after such a
// pause, and its count never gets past ours, however the guesses are spread.
function ldap_failure_window(array $settings): int
{
    return max(1, (int) $settings['max_failures']) * max(1, (int) $settings['lockout_reset']) * 60 + 60;
}

// What keeps these settings from being used at all, or null. Passwords go
// through this connection: in the clear, anyone on the network would read them.
function ldap_problem(array $settings): ?string
{
    if (!extension_loaded('ldap')) {
        return 'no_extension';
    }
    if (!isset(LDAP_KINDS[$settings['type']]) || trim((string) $settings['base']) === '') {
        return 'incomplete';
    }
    // All of one kind: STARTTLS is asked for once, for whichever server answers,
    // and one that is encrypted from the start refuses it.
    $scheme = $settings['starttls'] === true && preg_match('#^\s*ldap://#i', $settings['uri']) ? 'ldap' : 'ldaps';
    foreach (preg_split('/\s+/', trim($settings['uri'])) as $uri) {
        if (!preg_match("#^$scheme://#i", $uri)) {
            return 'cleartext';
        }
    }
    return null;
}

// The servers of the "uri" setting, the first that accepts a connection first. Each that
// is switched off would otherwise be waited for at every connection, and a sign-in
// opens two. One that did not answer is tried last for a minute.
function ldap_servers(array $settings): string
{
    $servers = preg_split('/\s+/', trim($settings['uri']));
    if (count($servers) === 1) {
        return $servers[0];
    }
    $mark = static fn (string $uri): string => 'server:' . substr(hash('sha256', $uri), 0, 16);
    $failed = static fn (string $uri): bool => abs(time() - (last_milestone($mark($uri)) ?? 0)) < 60;
    $late = array_filter($servers, $failed);
    foreach ([...array_diff($servers, $late), ...$late] as $uri) {
        $at = parse_url($uri);
        $port = $at['port'] ?? (strtolower($at['scheme'] ?? '') === 'ldaps' ? 636 : 389);
        $connection = @fsockopen($at['host'] ?? '', $port, $code, $message, LDAP_PATIENCE);
        if ($connection !== false) {
            fclose($connection);
            return implode(' ', [$uri, ...array_diff($servers, [$uri])]);
        }
        milestone($mark($uri));
    }
    throw new DirectoryUnreachable('none of the servers can be reached');
}

// A connection that is encrypted, to a server whose certificate was checked, and
// that nobody has signed in to yet.
function ldap_dial(array $settings): LDAP\Connection
{
    $problem = ldap_problem($settings);
    if ($problem !== null) {
        throw new DirectoryUnavailable("the \"ldap\" setting cannot be used: $problem");
    }
    // Options about certificates only count when set for every connection.
    ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_HARD);
    if ($settings['ca'] !== '') {
        if (!is_readable($settings['ca'])) {
            throw new DirectoryUnavailable("cannot read the certificate authority {$settings['ca']}");
        }
        ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $settings['ca']);
    }
    $ldap = @ldap_connect(ldap_servers($settings));
    if ($ldap === false) {
        throw new DirectoryUnavailable('the address of the directory is malformed');
    }
    ldap_set_option($ldap, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($ldap, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($ldap, LDAP_OPT_NETWORK_TIMEOUT, LDAP_PATIENCE);
    ldap_set_option($ldap, LDAP_OPT_TIMELIMIT, 5);
    // The two above do not cover a server that takes the call and then says
    // nothing: STARTTLS would wait for it for ever.
    ldap_set_option($ldap, LDAP_OPT_TIMEOUT, 5);
    if ($settings['starttls'] === true && !preg_match('#^ldaps://#i', trim($settings['uri'])) && !@ldap_start_tls($ldap)) {
        ldap_fail($ldap, 'no encrypted connection');
    }
    return $ldap;
}

function ldap_fail(LDAP\Connection $ldap, string $what): never
{
    ldap_get_option($ldap, LDAP_OPT_DIAGNOSTIC_MESSAGE, $detail);
    $message = "$what: " . ldap_error($ldap) . (($detail ?? '') === '' ? '' : " ($detail)");
    // Server down, no answer in time, no connection.
    throw in_array(ldap_errno($ldap), [-1, -5, -11], true) ? new DirectoryUnreachable($message) : new DirectoryUnavailable($message);
}

// A connection that can look people up, as the account made for that.
function ldap_reader(array $settings): LDAP\Connection
{
    $ldap = ldap_dial($settings);
    $named = $settings['bind_dn'] !== '';
    // A name without a password is not refused by every server: it is let in as
    // nobody, and then finds nothing.
    if ($named && $settings['bind_pass'] === '') {
        throw new DirectoryUnavailable('bind_dn has no bind_pass');
    }
    if (!@ldap_bind($ldap, $named ? $settings['bind_dn'] : null, $named ? $settings['bind_pass'] : null)) {
        ldap_fail($ldap, 'the directory refused the reading account');
    }
    return $ldap;
}

// Whether this password opens this entry. An empty one is refused before being
// sent: many servers answer it with a success that means "you are nobody".
//
// $why is the rule that kept a right password from being enough, when the directory says.
function ldap_password_opens(array $settings, string $dn, string $password, ?string &$why = null): bool
{
    if ($password === '' || str_contains($password, "\0")) {
        return false;
    }
    $ldap = ldap_dial($settings);
    if (@ldap_bind($ldap, $dn, $password)) {
        return true;
    }
    // 49 is a wrong password, and all the rest a rule of the directory about
    // this account: 53 is what OpenLDAP says of one that is locked.
    if (in_array(ldap_errno($ldap), [49, 53, 50, 19, 48, 32, 34], true)) {
        ldap_get_option($ldap, LDAP_OPT_DIAGNOSTIC_MESSAGE, $detail);
        $why = match (preg_match('/\bdata (\w+)/', (string) $detail, $m) === 1 ? $m[1] : '') {
            '532' => 'their password has expired',
            '773' => 'they have to change their password first',
            '533' => 'their account is disabled there',
            '701' => 'their account has expired there',
            '775' => 'their account is locked there',
            default => null,
        };
        return false;
    }
    ldap_fail($ldap, 'the directory did not check the password');
}

// The condition that finds somebody by what they typed.
function ldap_by_login(array $settings, string $typed): string
{
    $value = ldap_escape($typed, '', LDAP_ESCAPE_FILTER);
    return '(|' . implode('', array_map(static fn (string $name): string => "($name=$value)", $settings['login'])) . ')';
}

// The same by what never changes, which may be binary: every byte is escaped.
function ldap_by_id(array $settings, string $id): string
{
    return "({$settings['id']}=" . ldap_escape((string) hex2bin($id)) . ')';
}

// The one person this condition finds, and what the groups say of them. Null when
// there is nobody, or when several people answer to it.
//
// @return ?array{source:string,dn:string,id:string,name:string,stamp:string,member:bool,admin:bool}
function ldap_person(LDAP\Connection $ldap, array $settings, string $condition): ?array
{
    $wanted = [$settings['name'], $settings['id'], $settings['stamp'], 'accountExpires'];
    $found = @ldap_search($ldap, $settings['base'], "(&{$settings['filter']}$condition)", $wanted, 0, 2);
    // 4: more people than the two asked for.
    if ($found === false || !in_array(ldap_errno($ldap), [0, 4], true)) {
        ldap_fail($ldap, 'the search failed');
    }
    $entry = ldap_first_entry($ldap, $found);
    if ($entry === false) {
        // An account that lost the right to read finds nobody either. Taken for
        // an answer, that would sign the whole company out.
        $anyone = @ldap_search($ldap, $settings['base'], $settings['filter'], ['1.1'], 0, 1);
        if ($anyone === false || ldap_count_entries($ldap, $anyone) === 0) {
            throw new DirectoryUnavailable('the reading account does not see anybody');
        }
        return null;
    }
    if (ldap_next_entry($ldap, $entry) !== false) {
        error_log('StashBin: several people in the directory answer to the same name; none is let in.');
        return null;
    }
    $value = static fn (string $name): string => (string) (@ldap_get_values_len($ldap, $entry, $name)[0] ?? '');
    $id = $value($settings['id']);
    $name = $value($settings['name']);
    if ($id === '' || $name === '') {
        throw new RecordUnclear(ldap_get_dn($ldap, $entry) . " shows no {$settings['id']} or no {$settings['name']}");
    }
    if (!valid_username($name)) {
        error_log('StashBin: somebody in the directory has a name that cannot be used here; they are not let in.');
        return null;
    }
    $dn = (string) ldap_get_dn($ldap, $entry);
    $member = $settings['group'] === '' || ldap_in_group($ldap, $settings, $settings['group'], $dn, $name);
    if (!$member && !ldap_group_speaks($ldap, $settings, $settings['group'])) {
        throw new DirectoryUnavailable("the group {$settings['group']} shows no member: check its name, and what bind_dn may read");
    }
    $expired = ldap_account_expired($value('accountExpires'), time());
    return [
        'source' => 'ldap',
        'dn' => $dn,
        'id' => bin2hex($id),
        'name' => $name,
        'stamp' => $value($settings['stamp']),
        'member' => !$expired && $member,
        'admin' => !$expired && $settings['admin_group'] !== ''
            && ldap_in_group($ldap, $settings, $settings['admin_group'], $dn, $name),
    ];
}

// Active Directory counts in tenths of a microsecond from the year 1601. Nothing,
// zero and the largest number there is all mean "never".
function ldap_account_expired(string $value, int $now): bool
{
    return $value !== '' && $value !== '0' && $value !== '9223372036854775807'
        && intdiv((int) $value, 10_000_000) - 11_644_473_600 <= $now;
}

// A group that is not there is a mistake in the settings, not an empty group.
function ldap_in_group(LDAP\Connection $ldap, array $settings, string $group, string $dn, string $name): bool
{
    $condition = strtr($settings['member'], [
        '{dn}' => ldap_escape($dn, '', LDAP_ESCAPE_FILTER),
        '{name}' => ldap_escape($name, '', LDAP_ESCAPE_FILTER),
    ]);
    return ldap_group_meets($ldap, $group, $condition);
}

// Whether this group shows at least one member. One that is empty, one whose members the
// reading account may not see, and something that is no group at all look the same.
function ldap_group_speaks(LDAP\Connection $ldap, array $settings, string $group): bool
{
    return ldap_group_meets($ldap, $group, preg_replace('/(?::[\w.]+:)?=\{\w+\}/', '=*', $settings['member']));
}

function ldap_group_meets(LDAP\Connection $ldap, string $group, string $condition): bool
{
    $found = @ldap_read($ldap, $group, $condition, ['1.1']);
    // Sent to another server, as Active Directory does for a name outside its domain,
    // PHP finds nothing and does not call it a failure.
    if ($found === false || ldap_errno($ldap) !== 0) {
        ldap_fail($ldap, "the group $group cannot be read");
    }
    return ldap_count_entries($ldap, $found) > 0;
}
