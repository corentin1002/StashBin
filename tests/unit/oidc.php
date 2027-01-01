<?php
// src/oidc.php and the sealing of src/sso.php
declare(strict_types=1);

group('Single sign-on — what the provider says');

$sso = sso_settings(['sso' => [
    'issuer' => 'https://login.example/tenant/', 'client_id' => 'us', 'client_secret' => 's3cret',
    'group' => 'staff', 'admin_group' => 'admins',
]]);
$now = 1_800_000_000;
$good = ['iss' => 'https://login.example/tenant', 'aud' => 'us', 'exp' => $now + 300, 'iat' => $now, 'sub' => 'abc', 'nonce' => 'n'];
$jwt = static fn (array $claims): string => 'e30.' . to_base64url(json_encode($claims)) . '.x';
$read = static fn (array $change, ?string $nonce = 'n'): ?array
    => sso_claims($jwt(array_filter($change + $good, static fn ($v) => $v !== null)), $sso, $nonce, $now);

test('a token for us, for this attempt and still valid is read', function () use ($read) {
    assert_eq('abc', $read([])['sub'], 'plain');
    assert_eq('abc', $read(['aud' => ['us', 'them'], 'azp' => 'us'])['sub'], 'several audiences, handed to us');
    assert_eq('abc', $read(['nonce' => null], null)['sub'], 'a renewal repeats no nonce');
    assert_eq('é', $read(['name' => 'é'])['name'], 'accents');
});

test('Google may leave the scheme out of its name, and nobody else', function () use ($jwt, $good, $now, $sso) {
    $google = ['issuer' => 'https://accounts.google.com'] + $sso;
    $bare = $jwt(['iss' => 'accounts.google.com'] + $good);
    assert_eq('https://accounts.google.com', sso_claims($bare, $google, 'n', $now)['iss'] ?? null, 'taken for the usual one');
    assert_eq(null, sso_claims($jwt(['iss' => 'login.example/tenant'] + $good), $sso, 'n', $now), 'another provider');
});

test('any other token is refused', function () use ($read, $now, $sso) {
    foreach ([
        'another issuer' => ['iss' => 'https://login.example/other'],
        'no issuer' => ['iss' => null],
        'somebody else\'s' => ['aud' => 'them'],
        'several audiences, handed to nobody' => ['aud' => ['us', 'them']],
        'handed to somebody else' => ['azp' => 'them'],
        'expired' => ['exp' => $now - 600],
        'no expiry' => ['exp' => null],
        'from the future' => ['iat' => $now + 600],
        'another attempt' => ['nonce' => 'm'],
        'no nonce' => ['nonce' => null],
        'a nonce that is no text' => ['nonce' => ['n']],
        'nobody' => ['sub' => ''],
        'somebody who is no text' => ['sub' => 0],
    ] as $what => $change) {
        assert_eq(null, $read($change), $what);
    }
    foreach (['', 'x', 'a.b', 'a.b.c', 'a.' . to_base64url('"text"') . '.c'] as $token) {
        assert_eq(null, sso_claims($token, $sso, 'n', $now), "not a token: $token");
    }
});

test('people are known by the provider and its identifier, never by their name', function () use ($sso) {
    $id = static fn (array $claims, array $change = []): string
        => sso_person($claims + ['sub' => '1', 'preferred_username' => 'alice'], $change + $sso)['id'];
    assert_eq($id([]), $id(['preferred_username' => 'renamed']), 'another name');
    assert_true($id([]) !== $id(['sub' => '2']), 'another person with the same name');
    assert_true($id([]) !== $id([], ['issuer' => 'https://elsewhere.example']), 'the same number at another provider');
});

test('groups are read as they come, and silence is not taken for an answer', function () use ($sso) {
    $person = static fn (array $claims): array => sso_person($claims + ['sub' => '1', 'preferred_username' => 'alice'], $sso);
    $said = static fn (array $claims): array => [$person($claims)['member'], $person($claims)['admin'], $person($claims)['certain']];
    assert_eq([true, true, true], $said(['groups' => ['staff', 'admins']]), 'both');
    assert_eq([true, false, true], $said(['groups' => 'staff']), 'one, not in a list');
    assert_eq([false, false, true], $said(['groups' => ['Staff', 'staff ', ['staff'], 1]]), 'only exactly');
    assert_eq([false, false, false], $said([]), 'none: out, but not for certain');
    assert_throws(static fn () => $person(['_claim_names' => ['groups' => 'src1']]), 'too many to list');
    assert_throws(static fn () => sso_person(['sub' => '1'], $sso), 'no name');
    assert_eq(true, sso_person(['sub' => '1', 'preferred_username' => 'a'], ['group' => '', 'admin_group' => ''] + $sso)['member'], 'no group asked for');
});

test('offline access is asked for where it exists, unless told not to', function () use ($sso) {
    $attempt = ['redirect' => 'https://us/sso.php', 'state' => 's', 'nonce' => 'n', 'verifier' => 'v'];
    $at = static fn (array $settings, array $scopes): string
        => sso_address($settings, ['authorization_endpoint' => 'https://p/a?x=1', 'scopes_supported' => $scopes], $attempt);
    assert_contains('https://p/a?x=1&response_type=code', $at($sso, []), 'an address that already has a question mark');
    assert_contains('offline_access', $at($sso, ['openid', 'offline_access']), 'offered');
    assert_not_contains('offline_access', $at($sso, ['openid']), 'not offered');
    assert_not_contains('offline_access', $at(['offline' => false] + $sso, ['offline_access']), 'told not to');
});

test('the setting has to be complete and over HTTPS', function () use ($sso) {
    assert_eq([null, null], [sso_settings([]), sso_settings(['sso' => ['issuer' => ' ']])], 'off');
    assert_eq(null, sso_problem($sso), 'fine');
    assert_eq('cleartext', sso_problem(['issuer' => 'http://login.example'] + $sso), 'http');
    assert_eq('incomplete', sso_problem(['client_secret' => ''] + $sso), 'no secret');
    foreach (['https://accounts.google.com', 'https://accounts.google.com/'] as $issuer) {
        assert_eq('anyone', sso_problem(['issuer' => $issuer, 'group' => ''] + $sso), 'a provider that answers for the whole world');
        assert_eq(null, sso_problem(['issuer' => $issuer, 'groups_claim' => 'hd', 'group' => 'example.com'] + $sso), 'unless it says for whom');
    }
});

test('Google is asked for the same thing in its own words', function () use ($sso) {
    $attempt = ['redirect' => 'https://us/sso.php', 'state' => 's', 'nonce' => 'n', 'verifier' => 'v'];
    $at = static fn (array $settings, array $more = []): string
        => sso_address($settings + $sso, ['authorization_endpoint' => 'https://p/a', 'scopes_supported' => ['openid']], $more + $attempt);
    $google = ['issuer' => 'https://accounts.google.com'];
    assert_contains('access_type=offline', $at($google), 'asked');
    assert_not_contains('offline_access', $at($google), 'not in words it refuses');
    assert_not_contains('prompt', $at($google), 'without a question each time');
    assert_contains('prompt=consent', $at($google, ['prompt' => 'consent']), 'only when there is one');
    assert_not_contains('access_type', $at($google + ['offline' => false]), 'told not to');
    assert_not_contains('access_type', $at([]), 'nobody else is');
});

test('a provider that can list the accounts is asked to, the others ask for a password', function () use ($sso) {
    assert_eq('login', sso_account_chooser($sso, []), 'nothing known');
    assert_eq('login', sso_account_chooser($sso, ['prompt_values_supported' => ['none', 'login']]), 'it cannot');
    assert_eq('select_account', sso_account_chooser($sso, ['prompt_values_supported' => ['login', 'select_account']]), 'it can');
    assert_eq('select_account', sso_account_chooser(['issuer' => 'https://login.microsoftonline.com/x/v2.0'] + $sso, []), 'it can, and does not say so');
});

test('what is kept to ask again is sealed, and only opens with the client secret', function () use ($sso) {
    $id = create_account('sealed', 'x');
    keep_grant($id, $sso, 'refresh-token-value');
    $stored = (string) db()->query("SELECT refresh FROM sso_grants WHERE user_id = $id")->fetchColumn();
    assert_not_contains('refresh-token-value', $stored . base64_decode($stored), 'not readable');
    assert_eq('refresh-token-value', open_grant($stored, $sso), 'opened');
    assert_eq(null, open_grant($stored, ['client_secret' => 'another'] + $sso), 'with another secret');
    assert_eq([null, null], [open_grant('', $sso), open_grant('AAAA', $sso)], 'nothing, or damaged');
    keep_grant($id, $sso, null);
    assert_eq(0, (int) db()->query("SELECT COUNT(*) FROM sso_grants WHERE user_id = $id")->fetchColumn(), 'none given, none kept');
    delete_account($id);
});
