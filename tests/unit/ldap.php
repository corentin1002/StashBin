<?php
// src/ldap.php, and what src/config.php makes of its setting
declare(strict_types=1);

group('Directory — the "ldap" setting');

$setting = ['type' => 'ad', 'uri' => 'ldaps://dc.example.org', 'base' => 'DC=example,DC=org'];
$completed = static fn (array $given): ?array => ldap_settings(['ldap' => $given + $setting]);

test('no setting, or one without an address, means no directory', function () {
    foreach ([[], ['ldap' => null], ['ldap' => []], ['ldap' => ['type' => 'ad', 'uri' => ' ']], ['ldap' => 'ldaps://x']] as $config) {
        assert_eq(null, ldap_settings($config), json_encode($config));
    }
});

test('each kind of directory comes with its own names, which can be replaced', function () use ($completed) {
    assert_eq(['sAMAccountName', 'objectGUID'], [$completed([])['name'], $completed([])['id']], 'Active Directory');
    assert_eq(['uid', 'entryUUID'], [$completed(['type' => 'LDAP'])['name'], $completed(['type' => 'LDAP'])['id']], 'the others');
    assert_eq('ipaUniqueID', $completed(['type' => 'ldap', 'id' => 'ipaUniqueID'])['id'], 'replaced');
});

test('a failure counts for as many pauses of the directory as there are failures allowed', function () use ($completed) {
    assert_eq(4 * 30 * 60 + 60, ldap_failure_window($completed([])), 'two hours unless told otherwise');
    assert_eq(6 * 15 * 60 + 60, ldap_failure_window($completed(['max_failures' => 6, 'lockout_reset' => 15])), 'both settings count');
    assert_eq(120, ldap_failure_window($completed(['max_failures' => 0, 'lockout_reset' => -5])), 'never nothing at all');
});

test('a connection in the clear, or half described, is refused', function () use ($completed) {
    $problem = static fn (array $given): ?string => ldap_problem($completed($given));
    assert_eq(null, $problem([]), 'ldaps://');
    assert_eq(null, $problem(['uri' => 'ldap://a ldap://b', 'starttls' => true]), 'STARTTLS');
    foreach ([['uri' => 'ldap://a'], ['uri' => 'ldaps://a ldap://b'], ['uri' => 'dc.example.org'],
        ['uri' => 'ldaps://a ldap://b', 'starttls' => true], ['uri' => 'ldap://a ldaps://b', 'starttls' => true], ['uri' => 'ldap://a', 'starttls' => 1]] as $given) {
        assert_eq('cleartext', $problem($given), json_encode($given));
    }
    assert_eq('incomplete', $problem(['type' => 'novell']), 'unknown kind');
    assert_eq('incomplete', $problem(['base' => '']), 'no base');
});

test('what was typed is escaped, and so is every byte of an identifier', function () use ($completed) {
    assert_eq('(|(uid=a\2a\29\28x\00))', ldap_by_login($completed(['type' => 'ldap']), "a*)(x\0"), 'typed');
    assert_eq('(objectguid=\28\2a\ff)', strtolower(ldap_by_id($completed([]), '282aff')), 'identifier');
});

test('an expiry date in Active Directory is read as such', function () {
    $filetime = static fn (int $at): string => (string) (($at + 11_644_473_600) * 10_000_000);
    foreach (['', '0', '9223372036854775807', $filetime(1001)] as $open) {
        assert_eq(false, ldap_account_expired($open, 1000), "open: $open");
    }
    assert_eq(true, ldap_account_expired($filetime(999), 1000), 'expired');
});

test('the environment completes the setting', function () {
    putenv('STASHBIN_LDAP_URI=ldaps://env');
    putenv('STASHBIN_LDAP_STARTTLS=yes');
    try {
        $config = env_overrides(['db' => '', 'ldap' => ['uri' => 'ldaps://file', 'base' => 'dc=file']]);
        assert_eq(['ldaps://env', 'dc=file', true], [$config['ldap']['uri'], $config['ldap']['base'], $config['ldap']['starttls']], 'over the file');
        assert_eq('ldaps://env', env_overrides(['db' => '', 'ldap' => null])['ldap']['uri'], 'without one');
    } finally {
        putenv('STASHBIN_LDAP_URI');
        putenv('STASHBIN_LDAP_STARTTLS');
    }
});
