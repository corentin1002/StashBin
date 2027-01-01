<?php
// Signing in through the provider: the round trip of the browser, and what lets
// us ask about somebody again once they are gone.
declare(strict_types=1);

// The provider no longer vouches for somebody, without saying that they left.
class AccessSuspended extends RuntimeException
{
}

const SSO_BAD_TOKEN = 'the ID token is not valid for us: check "client_id", and the clock of this server';

// How long somebody may take on the provider's pages.
const SSO_ATTEMPT = 900;

// Sends the browser to the provider. What is remembered here ties the answer to
// this browser and to this attempt: without it, an address prepared by somebody
// else would sign the visitor in to that person's account.
//
// $prompt is what the provider has to show even to somebody it already knows.
//
// $remember: whether this browser stays signed in afterwards, as with a password.
function sso_begin(array $settings, string $prompt = '', bool $remember = false): never
{
    $provider = reach('sso', static fn () => sso_provider($settings));
    start_session();
    if ($prompt === '' && !empty($_SESSION['sso_refused'])) {
        $prompt = sso_account_chooser($settings, $provider);
    }
    unset($_SESSION['sso_refused']);
    // One for each tab: whoever clicks twice may come back from either.
    $state = random_token(24);
    $_SESSION['sso'] = array_slice(array_filter((array) ($_SESSION['sso'] ?? []), 'is_array'), -4) + [$state => [
        'state' => $state,
        'nonce' => random_token(24),
        'verifier' => random_token(48),
        'redirect' => base_url() . 'sso.php',
        'prompt' => $prompt,
        'remember' => $remember,
        'at' => time(),
    ]];
    header('Location: ' . sso_address($settings, $provider, $_SESSION['sso'][$state]));
    exit;
}

// The account the provider's answer opens, or the reason there is none:
// "expired", "cancelled" or "refused". Throws DirectoryUnavailable when nothing was
// said about the person.
function sso_finish(array $settings, array $answer): array|string
{
    start_session();
    $attempt = $_SESSION['sso'][field($answer, 'state')] ?? null;
    // Once, whatever comes of it.
    unset($_SESSION['sso'][field($answer, 'state')]);
    if (!is_array($attempt) || time() - $attempt['at'] > SSO_ATTEMPT) {
        return 'expired';
    }
    if (field($answer, 'error') !== '') {
        if (field($answer, 'error') === 'access_denied') {
            return 'cancelled';
        }
        // Out of order, or our settings: nothing was said about the person.
        throw new DirectoryUnavailable('the provider sent the visitor back with '
            . json_encode([substr(field($answer, 'error'), 0, 100), substr(field($answer, 'error_description'), 0, 300)], JSON_INVALID_UTF8_SUBSTITUTE));
    }
    // RFC 9207: a provider that signs its answers with its name.
    $issuer = field($answer, 'iss');
    if ($issuer !== '' && rtrim($issuer, '/') !== rtrim($settings['issuer'], '/')) {
        return 'expired';
    }
    $provider = reach('sso', static fn () => sso_provider($settings));
    $tokens = sso_tokens($settings, $provider, [
        'grant_type' => 'authorization_code',
        'code' => field($answer, 'code'),
        'redirect_uri' => $attempt['redirect'],
        'code_verifier' => $attempt['verifier'],
    ]);
    if ($tokens === null) {
        // The code is not worth anything, any more or for us.
        return 'expired';
    }
    $claims = sso_claims(field($tokens, 'id_token'), $settings, $attempt['nonce'], time());
    if ($claims === null) {
        throw new DirectoryUnavailable(SSO_BAD_TOKEN);
    }
    $person = sso_person($claims, $settings);
    $name = valid_username($person['name']) ? "\"{$person['name']}\"" : 'somebody whose name cannot be used here';
    if (!$person['member']) {
        // A group given by name where the provider sends identifiers, or a claim it was
        // never told to add, refuses everybody: this is where it shows.
        $given = $claims[$settings['groups_claim']] ?? null;
        log_event("single sign-on turns $name away: not in \"group\"; the provider gives "
            . ($given === null ? "no \"{$settings['groups_claim']}\" at all" : count((array) $given) . " value(s) in \"{$settings['groups_claim']}\""));
        return 'refused';
    }
    $account = valid_username($person['name']) ? directory_account($person) : null;
    if ($account === null) {
        log_event("single sign-on turns $name away" . (valid_username($person['name']) ? ': the account is disabled here' : ''));
        return 'refused';
    }
    // One we did not ask for ends with the visit to the provider, half an hour later
    // maybe, and its end would pass for that of the person's access.
    $renewal = sso_asks_offline($settings, $provider) ? $tokens['refresh_token'] ?? null : null;
    $google = $settings['offline'] && sso_is_google($settings);
    if ($renewal === null && $google && held_grant((int) $account['id'], $settings) === null && $attempt['prompt'] !== 'consent') {
        // Given once, when they first agreed, and lost since: it takes agreeing again.
        sso_begin($settings, 'consent', $attempt['remember']);
    }
    if ($renewal !== null || !$google) {
        keep_grant((int) $account['id'], $settings, $renewal);
    }
    note_login((int) $account['id']);
    return ['remember' => $attempt['remember']] + $account;
}

// Asks the provider about somebody who is not there, with the refresh token of
// their last visit. Returns the person, whose "member" is false when they are out,
// or false when nothing can be said.
//
// $wait: nothing else vouches for them, so if another request is already asking,
// its answer is worth waiting for.
function sso_again(array $user, array $settings, bool $wait): array|false
{
    if (!$settings['offline']) {
        return false;
    }
    // One request asks, the others make do with the last answer: some providers
    // take a refresh token used twice for a stolen one, and cancel everything.
    $stmt = db()->prepare('UPDATE sso_grants SET asked = ? WHERE user_id = ? AND (asked < ? OR asked > ?)');
    $stmt->execute([time(), $user['id'], time() - 30, time()]);
    if ($stmt->rowCount() !== 1) {
        return $wait && sso_confirmed_meanwhile($user) ? sso_unchanged($user) : false;
    }
    $token = held_grant((int) $user['id'], $settings);
    if ($token === null) {
        return false;
    }
    $tokens = sso_tokens($settings, reach('sso', static fn () => sso_provider($settings)), ['grant_type' => 'refresh_token', 'refresh_token' => $token]);
    if ($tokens === null) {
        // Gone, or simply away for too long. Signing in again tells which.
        throw new AccessSuspended();
    }
    if (isset($tokens['refresh_token'])) {
        keep_grant((int) $user['id'], $settings, $tokens['refresh_token']);
    }
    if (!isset($tokens['id_token'])) {
        // Still there, says a provider that repeats nothing else.
        return sso_unchanged($user);
    }
    $claims = sso_claims(field($tokens, 'id_token'), $settings, null, time());
    if ($claims === null) {
        throw new RecordUnclear(SSO_BAD_TOKEN);
    }
    // Google may leave out of a renewal what it says at a sign-in. The address of the
    // company does not change, and somebody who left gets no renewal.
    if (sso_is_google($settings) && !isset($claims[$settings['groups_claim']])) {
        return sso_unchanged($user);
    }
    $person = sso_person($claims, $settings);
    if ($person['id'] !== $user['external_id']) {
        throw new RecordUnclear('the provider answered about somebody else');
    }
    if (!$person['member'] && !$person['certain']) {
        throw new AccessSuspended();
    }
    // A name that cannot be used here is no reason to leave.
    return valid_username($person['name']) ? $person : ['name' => $user['username']] + $person;
}

function sso_unchanged(array $user): array
{
    $user = account_of_person($user['external_id'], 'sso') ?? $user;
    return [
        'source' => 'sso', 'id' => $user['external_id'], 'name' => $user['username'], 'stamp' => '',
        'member' => true, 'admin' => (int) $user['is_admin'] === 1,
    ];
}

// Whether the request that is asking about this person gets a good answer.
function sso_confirmed_meanwhile(array $user): bool
{
    for ($i = 0; $i < 50; $i++) {
        $stmt = db()->prepare(
            'SELECT u.verified FROM users u JOIN sso_grants g ON g.user_id = u.id WHERE u.id = ? AND u.session_epoch = ?'
        );
        $stmt->execute([$user['id'], $user['session_epoch']]);
        $verified = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($verified === false || (int) $verified !== (int) $user['verified']) {
            return $verified !== false;
        }
        usleep(200_000);
    }
    return false;
}

// Encrypted with the client secret, without which it is of no use anyway: a copy
// of the database gives nobody away.
function keep_grant(int $user, array $settings, mixed $token): void
{
    atomically(static function () use ($user, $settings, $token): void {
        db()->prepare('DELETE FROM sso_grants WHERE user_id = ?')->execute([$user]);
        if (is_string($token) && $token !== '') {
            $iv = random_bytes(12);
            $sealed = openssl_encrypt($token, 'aes-256-gcm', grant_key($settings), OPENSSL_RAW_DATA, $iv, $tag);
            db()->prepare('INSERT INTO sso_grants (user_id, refresh, asked) VALUES (?, ?, ?)')
                ->execute([$user, base64_encode($iv . $tag . $sealed), time()]);
        }
    });
}

function held_grant(int $user, array $settings): ?string
{
    $stmt = db()->prepare('SELECT refresh FROM sso_grants WHERE user_id = ?');
    $stmt->execute([$user]);
    $sealed = (string) $stmt->fetchColumn();
    $stmt->closeCursor();
    return open_grant($sealed, $settings);
}

// Null when it was sealed with another client secret.
function open_grant(string $sealed, array $settings): ?string
{
    $bytes = (string) base64_decode($sealed);
    if (strlen($bytes) <= 28) {
        return null;
    }
    $token = openssl_decrypt(
        substr($bytes, 28), 'aes-256-gcm', grant_key($settings), OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16)
    );
    return $token === false ? null : $token;
}

function grant_key(array $settings): string
{
    return hash_hmac('sha256', 'stashbin refresh token', $settings['client_secret'], true);
}

// Closes what an account has open until it signs in again. Nothing says the person has
// left: it remains an administrator if it was one.
function suspend_access(int $id): void
{
    db()->prepare('DELETE FROM sso_grants WHERE user_id = ?')->execute([$id]);
    close_access($id, rights: false);
}

// For the administration page: "off", "ok", or what is wrong.
function sso_state(): string
{
    $settings = sso_settings(config());
    if ($settings === null) {
        return 'off';
    }
    $problem = sso_problem($settings);
    if ($problem !== null) {
        return $problem;
    }
    try {
        $provider = reach('sso', static fn () => sso_provider($settings));
    } catch (DirectoryUnavailable $e) {
        log_breakdown('sso', $e);
        return 'unreachable';
    }
    try {
        sso_check_secret($settings, $provider);
    } catch (DirectoryUnavailable $e) {
        log_breakdown('sso', $e);
        return $e instanceof DirectoryUnreachable ? 'unreachable' : 'refused';
    }
    return local_admin_exists() ? 'ok' : 'no_local_admin';
}
