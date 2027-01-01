<?php
// Talking to the company's OpenID Connect provider: Microsoft Entra ID, Google,
// Okta, Keycloak… Nothing here knows about our accounts: see src/company.php.
//
// OpenID Connect Core 1.0, authorization code flow, with PKCE (RFC 7636).
declare(strict_types=1);

// The "sso" setting, completed; null when there is no provider.
function sso_settings(array $config): ?array
{
    $given = $config['sso'] ?? null;
    if (!is_array($given) || trim((string) ($given['issuer'] ?? '')) === '') {
        return null;
    }
    return $given + [
        'client_id' => '',
        'client_secret' => '',
        'label' => 'SSO',
        'group' => '',
        'admin_group' => '',
        'groups_claim' => 'groups',
        'name' => 'preferred_username',
        'scope' => 'openid profile email',
        'offline' => true,
        'ca' => '',
        'recheck' => 900,
        'grace' => 86400,
    ];
}

// Providers that answer for anybody in the world. Their own group or claim is then the
// only thing that says who belongs to the company.
const SHARED_ISSUERS = [
    'https://accounts.google.com',
    'https://gitlab.com',
    // Personal Microsoft accounts.
    'https://login.microsoftonline.com/9188040d-6c67-4c5b-b112-36a304b66dad/v2.0',
];

// What keeps these settings from being used at all, or null.
function sso_problem(array $settings): ?string
{
    if (!extension_loaded('curl') || !extension_loaded('openssl')) {
        return 'no_extension';
    }
    if (trim($settings['client_id']) === '' || trim($settings['client_secret']) === '') {
        return 'incomplete';
    }
    if (!is_https_address($settings['issuer'])) {
        return 'cleartext';
    }
    return $settings['group'] === '' && in_array(strtolower(rtrim($settings['issuer'], '/')), SHARED_ISSUERS, true) ? 'anyone' : null;
}

function is_https_address(mixed $address): bool
{
    return is_string($address) && preg_match('#^https://[^/\s]+#i', $address) === 1;
}

// One request to the provider, and the JSON it answers. Over HTTPS, with the
// certificate checked: everything the provider says is believed on that alone.
//
// @return array{int,array} status and content
function sso_request(array $settings, string $url, ?array $form = null, array $headers = []): array
{
    if (!is_https_address($url)) {
        throw new DirectoryUnavailable('the provider gives an address that is not HTTPS');
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json', ...$headers],
    ]);
    if ($settings['ca'] !== '') {
        curl_setopt($curl, CURLOPT_CAINFO, $settings['ca']);
    }
    if ($form !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        throw new DirectoryUnreachable('the provider cannot be reached: ' . curl_error($curl));
    }
    $answer = json_decode($body, true);
    if (!is_array($answer) || $status >= 500 || $status === 429) {
        throw new DirectoryUnavailable("the provider answered with status $status");
    }
    return [$status, $answer];
}

// Where to send people and ask questions, as the provider describes itself.
function sso_provider(array $settings): array
{
    $problem = sso_problem($settings);
    if ($problem !== null) {
        throw new DirectoryUnavailable("the \"sso\" setting cannot be used: $problem");
    }
    [$status, $provider] = sso_request($settings, rtrim($settings['issuer'], '/') . '/.well-known/openid-configuration');
    if ($status !== 200) {
        throw new DirectoryUnavailable("the provider does not describe itself: status $status");
    }
    // Entra ID's "common" address lets every company in the world sign in, and
    // gives itself away here: it does not name one.
    if (rtrim(field($provider, 'issuer'), '/') !== rtrim($settings['issuer'], '/')) {
        throw new DirectoryUnavailable('the provider calls itself "' . field($provider, 'issuer') . '", not what "issuer" says');
    }
    foreach (['authorization_endpoint', 'token_endpoint'] as $address) {
        if (!is_https_address($provider[$address] ?? null)) {
            throw new DirectoryUnavailable("the provider gives no usable $address");
        }
    }
    return $provider;
}

// Whether we ask for what lets us ask again later, without the person being there.
function sso_asks_offline(array $settings, array $provider): bool
{
    return $settings['offline']
        && (in_array('offline_access', (array) ($provider['scopes_supported'] ?? []), true) || sso_is_google($settings));
}

// Google has its own way of being asked that, and only answers the first time somebody
// agrees to it.
function sso_is_google(array $settings): bool
{
    return strtolower((string) parse_url($settings['issuer'], PHP_URL_HOST)) === 'accounts.google.com';
}

// Where to send the visitor, for this attempt.
function sso_address(array $settings, array $provider, array $attempt): string
{
    $scope = $settings['scope'];
    $google = sso_is_google($settings);
    if (!$google && sso_asks_offline($settings, $provider)) {
        $scope .= ' offline_access';
    }
    $address = $provider['authorization_endpoint'];
    return $address . (str_contains($address, '?') ? '&' : '?') . http_build_query([
        'response_type' => 'code',
        'client_id' => $settings['client_id'],
        'redirect_uri' => $attempt['redirect'],
        'scope' => $scope,
        'state' => $attempt['state'],
        'nonce' => $attempt['nonce'],
        'code_challenge' => to_base64url(hash('sha256', $attempt['verifier'], true)),
        'code_challenge_method' => 'S256',
    ] + ($google && $settings['offline'] ? ['access_type' => 'offline'] : [])
        + (($attempt['prompt'] ?? '') === '' ? [] : ['prompt' => $attempt['prompt']]));
}

// What has the provider ask who somebody is although it knows: turned away under one
// account, they would otherwise be sent back at once under the same one. Every provider
// has to understand "login"; the other one only lists the accounts.
function sso_account_chooser(array $settings, array $provider): string
{
    $lists = in_array('select_account', (array) ($provider['prompt_values_supported'] ?? []), true)
        || in_array(strtolower((string) parse_url($settings['issuer'], PHP_URL_HOST)), ['accounts.google.com', 'login.microsoftonline.com'], true);
    return $lists ? 'select_account' : 'login';
}

// Exchanges a code, or a refresh token, for what the provider says of somebody.
// Null when it refuses.
function sso_tokens(array $settings, array $provider, array $grant): ?array
{
    $methods = (array) ($provider['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic']);
    $headers = [];
    if (in_array('client_secret_basic', $methods, true)) {
        $headers[] = 'Authorization: Basic '
            . base64_encode(urlencode($settings['client_id']) . ':' . urlencode($settings['client_secret']));
    } else {
        $grant += ['client_id' => $settings['client_id'], 'client_secret' => $settings['client_secret']];
    }
    [$status, $answer] = sso_request($settings, $provider['token_endpoint'], $grant, $headers);
    if ($status === 200) {
        return $answer;
    }
    // The first is about the person, and the others want to see them again, for a second
    // factor maybe.
    $error = $answer['error'] ?? '';
    if (in_array($error, ['invalid_grant', 'interaction_required', 'login_required', 'consent_required'], true)) {
        return null;
    }
    $message = 'the provider refused the exchange: ' . json_encode([$answer['error'] ?? $status, $answer['error_description'] ?? '']);
    // About us, such as a client secret that ran out. Taken for an answer, it would sign
    // the whole company out.
    throw in_array($error, ['invalid_client', 'unauthorized_client', 'invalid_scope', 'unsupported_grant_type'], true)
        ? new DirectoryUnavailable($message)
        : new RecordUnclear($message);
}

// Throws when the provider does not take us for who we are, as on the day a client secret
// runs out. Asks for a renewal that cannot work: being refused for that reason, and not
// for who is asking, means the secret is right.
function sso_check_secret(array $settings, array $provider): void
{
    try {
        sso_tokens($settings, $provider, ['grant_type' => 'refresh_token', 'refresh_token' => 'none']);
    } catch (RecordUnclear) {
        // It looked at the renewal.
    }
}

// What an ID token says, or null when it is not for us, not for this attempt, or
// no longer valid.
//
// Its signature is not looked at: it was handed to us by the provider itself,
// over a connection whose certificate was checked, which section 3.1.3.7 accepts
// in its place. A token that came any other way must never be given to this.
function sso_claims(string $token, array $settings, ?string $nonce, int $now): ?array
{
    $parts = explode('.', $token);
    $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
    if (!is_array($claims)) {
        return null;
    }
    // Google's documentation allows it to leave the scheme out.
    if (sso_is_google($settings) && field($claims, 'iss') === 'accounts.google.com') {
        $claims['iss'] = 'https://accounts.google.com';
    }
    $audience = (array) ($claims['aud'] ?? []);
    $leeway = 300;
    $valid = rtrim(field($claims, 'iss'), '/') === rtrim($settings['issuer'], '/')
        && in_array($settings['client_id'], $audience, true)
        && (count($audience) === 1 || ($claims['azp'] ?? null) === $settings['client_id'])
        && (!isset($claims['azp']) || $claims['azp'] === $settings['client_id'])
        && is_numeric($claims['exp'] ?? null) && $claims['exp'] > $now - $leeway
        && is_numeric($claims['iat'] ?? null) && $claims['iat'] < $now + $leeway
        && is_string($claims['sub'] ?? null) && $claims['sub'] !== ''
        && ($nonce === null || (is_string($claims['nonce'] ?? null) && hash_equals($nonce, $claims['nonce'])));
    return $valid ? $claims : null;
}

// The person these claims are about, in the shape src/company.php expects.
//
// Known by the provider's permanent identifier, never by a name or an address:
// those change hands. The provider is part of it, since another one could give
// the same identifier to somebody else.
function sso_person(array $claims, array $settings): array
{
    $name = $claims[$settings['name']] ?? '';
    // Google does not give the usual one. A claim that was asked for by name is
    // not replaced: a typing mistake would rename everybody.
    if ($name === '' && $settings['name'] === 'preferred_username') {
        $name = $claims['email'] ?? '';
    }
    if (!is_string($name) || $name === '') {
        throw new RecordUnclear("the provider does not give \"{$settings['name']}\"");
    }
    $groups = $claims[$settings['groups_claim']] ?? null;
    $wanted = $settings['group'] !== '' || $settings['admin_group'] !== '';
    // Entra ID stops listing the groups of whoever is in more than 200.
    if ($wanted && $groups === null && isset($claims['_claim_names'][$settings['groups_claim']])) {
        throw new RecordUnclear('somebody is in too many groups for the provider to list them: see docs/ADMINISTRATION.md');
    }
    $groups = array_map(static fn (mixed $group): string => is_string($group) ? $group : '', (array) $groups);
    return [
        'source' => 'sso',
        'id' => hash('sha256', rtrim($settings['issuer'], '/') . "\n" . $claims['sub']),
        'name' => $name,
        'stamp' => '',
        'member' => $settings['group'] === '' || in_array($settings['group'], $groups, true),
        'admin' => $settings['admin_group'] !== '' && in_array($settings['admin_group'], $groups, true),
        // Belonging to no group and no longer being told about groups look alike.
        'certain' => $settings['group'] === '' || $groups !== [],
    ];
}
