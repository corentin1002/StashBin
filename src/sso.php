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
function sso_begin(array $settings): never
{
    $provider = sso_provider($settings);
    start_session();
    $_SESSION['sso'] = [
        'state' => random_token(24),
        'nonce' => random_token(24),
        'verifier' => random_token(48),
        'redirect' => base_url() . 'sso.php',
        'at' => time(),
    ];
    header('Location: ' . sso_address($settings, $provider, $_SESSION['sso']));
    exit;
}

// The account the provider's answer opens, or the reason there is none:
// "expired", "cancelled" or "refused".
function sso_finish(array $settings, array $answer): array|string
{
    start_session();
    $attempt = $_SESSION['sso'] ?? null;
    // Once, whatever comes of it.
    unset($_SESSION['sso']);
    if ($attempt === null || time() - $attempt['at'] > SSO_ATTEMPT
        || !hash_equals($attempt['state'], field($answer, 'state'))) {
        return 'expired';
    }
    if (field($answer, 'error') !== '') {
        return field($answer, 'error') === 'access_denied' ? 'cancelled' : 'refused';
    }
    // RFC 9207: a provider that signs its answers with its name.
    $issuer = field($answer, 'iss');
    if ($issuer !== '' && rtrim($issuer, '/') !== rtrim($settings['issuer'], '/')) {
        return 'refused';
    }
    $tokens = sso_tokens($settings, sso_provider($settings), [
        'grant_type' => 'authorization_code',
        'code' => field($answer, 'code'),
        'redirect_uri' => $attempt['redirect'],
        'code_verifier' => $attempt['verifier'],
    ]);
    if ($tokens === null) {
        return 'refused';
    }
    $claims = sso_claims(field($tokens, 'id_token'), $settings, $attempt['nonce'], time());
    if ($claims === null) {
        throw new DirectoryUnavailable(SSO_BAD_TOKEN);
    }
    $person = sso_person($claims, $settings);
    if (!$person['member'] || !valid_username($person['name'])) {
        return 'refused';
    }
    $account = directory_account($person);
    if ($account === null) {
        return 'refused';
    }
    keep_grant((int) $account['id'], $settings, $tokens['refresh_token'] ?? null);
    note_login((int) $account['id']);
    return $account;
}

// Asks the provider about somebody who is not there, with the refresh token of
// their last visit. Returns the person, whose "member" is false when they are out,
// or false when nothing can be said.
//
// $wait: nothing else vouches for them, so if another request is already asking,
// its answer is worth waiting for.
function sso_again(array $user, array $settings, bool $wait): array|false
{
    // One request asks, the others make do with the last answer: some providers
    // take a refresh token used twice for a stolen one, and cancel everything.
    $stmt = db()->prepare('UPDATE sso_grants SET asked = ? WHERE user_id = ? AND (asked < ? OR asked > ?)');
    $stmt->execute([time(), $user['id'], time() - 30, time()]);
    if ($stmt->rowCount() !== 1) {
        return $wait && sso_confirmed_meanwhile($user) ? sso_unchanged($user) : false;
    }
    $stmt = db()->prepare('SELECT refresh FROM sso_grants WHERE user_id = ?');
    $stmt->execute([$user['id']]);
    $token = open_grant((string) $stmt->fetchColumn(), $settings);
    $stmt->closeCursor();
    if ($token === null) {
        return false;
    }
    $tokens = sso_tokens($settings, sso_provider($settings), ['grant_type' => 'refresh_token', 'refresh_token' => $token]);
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
    try {
        $claims = sso_claims(field($tokens, 'id_token'), $settings, null, time());
        $person = $claims === null ? null : sso_person($claims, $settings);
    } catch (DirectoryUnavailable $e) {
        // About this person alone: the others need not wait for a minute.
        error_log('StashBin: sso: ' . $e->getMessage());
        return false;
    }
    if ($person === null) {
        error_log('StashBin: sso: ' . SSO_BAD_TOKEN . '.');
        return false;
    }
    if ($person['id'] !== $user['external_id']) {
        error_log('StashBin: sso: the provider answered about somebody else.');
        return false;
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

// Closes what an account has open until it signs in again. Its API tokens stop
// but are not deleted: nothing says the person has left.
function suspend_access(int $id): void
{
    atomically(static function () use ($id): void {
        db()->prepare('UPDATE users SET verified = 0, session_epoch = session_epoch + 1 WHERE id = ?')->execute([$id]);
        db()->prepare('DELETE FROM sso_grants WHERE user_id = ?')->execute([$id]);
        withdraw_invitations_of($id);
    });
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
        sso_provider($settings);
    } catch (DirectoryUnavailable $e) {
        error_log('StashBin: sso: ' . $e->getMessage());
        return 'unreachable';
    }
    return local_admin_exists() ? 'ok' : 'no_local_admin';
}
