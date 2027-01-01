<?php
// What a request that creates a secret has to go through, in the order that makes it
// safe: who asks, then what they ask for. Nothing is stored here.
declare(strict_types=1);

// Why a request is refused, in the terms json_error() answers with.
class Refusal extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $name,
        public readonly array $vars = [],
        public readonly ?string $say = null,
    ) {
        parent::__construct($name);
    }
}

// Whoever sent this request, once they have proved it; otherwise it is answered here.
//
// @return array{bool, ?array} whether it is a program, and the account; null on an
// instance without any
function creation_caller(): array
{
    // Our own pages always send this header. Without it the caller is a program,
    // which has neither session nor cookie: it names its account, or shows a token,
    // with each request. The order matters behind a web server with a Basic password
    // of its own, which the browser adds to everything it sends.
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    $bearer = $csrf === null ? bearer_token() : null;
    $credentials = $csrf === null ? basic_credentials() : null;
    $program = $bearer !== null || $credentials !== null;
    // Before looking at who they are: closed, it is no place to try passwords.
    if ($program && !api_open(config())) {
        json_error(403, 'api_closed');
    }
    if ($bearer !== null) {
        if (!sent_json()) {
            json_error(415, 'json_expected');
        }
        $user = auth_enabled() ? token_owner($bearer, $unknown) : null;
        if ($user === null && auth_enabled() && $unknown === true) {
            // Called revoked, it would be replaced for nothing.
            json_error(503, 'directory_down');
        }
        if ($user === null && auth_enabled()) {
            header('WWW-Authenticate: Bearer realm="StashBin", error="invalid_token"');
            json_error(401, 'bad_token');
        }
    } elseif ($credentials !== null) {
        if (!sent_json()) {
            json_error(415, 'json_expected');
        }
        try {
            $user = auth_enabled() ? sign_in(...$credentials) : null;
        } catch (DirectoryUnavailable $e) {
            log_breakdown('ldap', $e);
            json_error(503, 'directory_down');
        }
        if (is_int($user)) {
            json_error(429, 'throttled');
        }
        if ($user === null && auth_enabled()) {
            basic_challenge();
            json_error(401, 'bad_credentials');
        }
    } else {
        if (!is_authorized()) {
            if ($csrf === null && api_open(config())) {
                basic_challenge();
            }
            json_error(401, 'unauthorized');
        }
        // The CSRF check does not depend on authentication: it stops another
        // site from having a visitor's browser create secrets.
        if (!check_csrf((string) $csrf)) {
            json_error(403, 'bad_csrf');
        }
        $user = current_user();
    }
    return [$program, $user];
}

// What a request asks for, in the terms of create_once(). The last word is the key of
// the link when the encryption was left to us, to be given back and forgotten.
//
// @param int $size how many bytes it came in
// @return array{array{key:?string,payload:string,reads:?int,password:bool,expires:?int,proof:?string}, ?string}
// @throws Refusal
function asked_secret(array $body, int $size, bool $program): array
{
    // Refused rather than ignored: with "max_read" for "max_reads", the secret
    // would be created without the limit, and nobody told.
    $unknown = unknown_field($body);
    if ($unknown !== null) {
        throw new Refusal(400, 'unknown_field', ['field' => $unknown, 'fields' => implode(', ', CREATION_FIELDS)]);
    }

    $key = $body['idempotency_key'] ?? null;
    if ($key !== null && !valid_idempotency_key($key)) {
        throw new Refusal(400, 'bad_request', ['field' => 'idempotency_key'], 'bad_field');
    }
    // With "secret", the key is ours to draw, and so is the proof.
    $proof = $body['link_proof'] ?? null;
    if ($proof !== null && (!valid_link_proof($proof) || isset($body['secret']))) {
        throw new Refusal(400, 'bad_request', ['field' => 'link_proof'], 'bad_field');
    }

    // A program may leave the encryption to us, where that is allowed. The key
    // is then handed back in the link, and forgotten with the text.
    $urlKey = null;
    if ($program && isset($body['secret'])) {
        if (!server_encryption(config())) {
            throw new Refusal(403, 'encryption_disabled');
        }
        if ($size > CLEAR_REQUEST_MAX) {
            throw new Refusal(413, 'too_large');
        }
        $password = $body['password'] ?? '';
        foreach (['secret' => is_string($body['secret']) && $body['secret'] !== '', 'password' => is_string($password), 'payload' => !isset($body['payload'])] as $field => $valid) {
            if (!$valid) {
                throw new Refusal(400, 'bad_request', ['field' => $field], 'bad_field');
            }
        }
        // Encrypted anew each time, under a key we forget: the link of the first
        // attempt could not be given again.
        if ($key !== null) {
            throw new Refusal(400, 'bad_request', say: 'key_with_secret');
        }
        [$body['payload'], $urlKey, $proof] = encrypt_secret($body['secret'], $password);
    } elseif (isset($body['password'])) {
        // Whoever sends it believes the reader will be asked for it.
        throw new Refusal(400, 'bad_request', say: 'password_alone');
    }
    if (!isset($body['payload']) || !is_array($body['payload'])) {
        throw new Refusal(400, 'bad_request', say: 'nothing_to_store');
    }

    // The payload is opaque to us; we only check that it has the expected shape.
    $payload = $body['payload'];
    foreach (['v', 'iv', 'salt', 'iter', 'pwd', 'ct'] as $field) {
        if (!array_key_exists($field, $payload)) {
            throw new Refusal(400, 'incomplete_payload');
        }
    }
    if (!valid_payload($payload)) {
        throw new Refusal(400, 'bad_payload');
    }
    $stored = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    // Neither guess is safe: "false" would destroy the secret, 1 would keep it.
    $burn = $body['burn'] ?? false;
    if (!is_bool($burn)) {
        throw new Refusal(400, 'bad_request', ['field' => 'burn'], 'bad_field');
    }
    $reads = read_limit($burn, $body['max_reads'] ?? null);
    if ($reads === false) {
        throw new Refusal(400, 'bad_reads');
    }

    // "custom" is not one of the configured lifetimes: it carries an instant of
    // the creator's own choosing, sent as a Unix timestamp.
    $rules = creation_rules(config());
    $expirations = config()['expirations'];
    $expireKey = $body['expire'] ?? $rules['default'];
    if ($expireKey !== 'custom' && isset($body['expires_at'])) {
        throw new Refusal(400, 'bad_expiry');
    }
    if ($expireKey === 'custom') {
        $expires = custom_expiry($body['expires_at'] ?? null, time());
        if ($expires === null) {
            throw new Refusal(400, 'bad_expiry', say: $program ? null : 'past_expiry');
        }
    } elseif (!is_string($expireKey) || !array_key_exists($expireKey, $expirations)) {
        throw new Refusal(400, 'unknown_expiration', ['choices' => implode(', ', [...array_keys($rules['lifetimes']), 'custom'])]);
    } else {
        $expires = $expirations[$expireKey] === null ? null : time() + $expirations[$expireKey];
    }

    $broken = broken_rule($rules, $reads, $expires, time());
    if ($broken !== null) {
        throw new Refusal(403, 'against_rules', $broken[1], $broken[0]);
    }
    return [
        ['key' => $key, 'payload' => $stored, 'reads' => $reads, 'password' => (bool) $payload['pwd'], 'expires' => $expires, 'proof' => $proof],
        $urlKey,
    ];
}

// Everything a request that creates a secret may hold.
const CREATION_FIELDS = ['payload', 'secret', 'password', 'expire', 'expires_at', 'burn', 'max_reads', 'idempotency_key', 'link_proof'];

// The first field of a request that means nothing to us, or null. Shortened: it
// goes back in the answer.
function unknown_field(array $body): ?string
{
    foreach (array_keys($body) as $name) {
        if (!in_array($name, CREATION_FIELDS, true)) {
            return preg_replace('/^(.{40}).+$/su', '$1…', (string) $name);
        }
    }
    return null;
}

// Validates an expiry instant chosen by the creator, given as a Unix timestamp
// in seconds. Returns null when it cannot be used, which the caller turns into
// a 400: never a silently corrected value, since a secret outliving what its
// author asked for is the one mistake that matters here.
//
// The upper bound is the end of year 9999, which is what a date input can
// express — a guard against a mistyped year, not a policy: "never" is on offer
// in the list above it.
function custom_expiry(mixed $value, int $now): ?int
{
    // JSON integers arrive as int; a numeric string is accepted rather than
    // refused on a technicality, but "12abc" or a float is not.
    if (is_string($value) && preg_match('/^\d{1,12}$/D', $value)) {
        $value = (int) $value;
    }
    if (!is_int($value) || $value <= $now || $value > 253402300799) {
        return null;
    }
    return $value;
}

// Whether each field of a payload has the type the reader's browser needs. The
// server understands none of the values, but it can tell that no browser could
// decrypt them — and it is better said to the author now than discovered by the
// recipient.
//
// "iter" is bounded because it is work imposed on whoever opens the link.
function valid_payload(array $payload): bool
{
    foreach (['iv', 'salt', 'ct'] as $field) {
        if (!is_string($payload[$field])) {
            return false;
        }
    }
    // These six fields and no other: one more would be a way to tell the server
    // something about a content it must know nothing of.
    return count($payload) === 6
        && in_array($payload['v'], [1, 2, 3], true)
        && preg_match('/^[A-Za-z0-9_-]{16}$/D', $payload['iv']) === 1
        && preg_match('/^[A-Za-z0-9_-]{22}$/D', $payload['salt']) === 1
        // The tag of AES-GCM at least, and what comes before the text from "v": 2 on.
        && strlen($payload['ct']) >= ($payload['v'] === 1 ? 22 : 28)
        && strspn($payload['ct'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_') === strlen($payload['ct'])
        && is_int($payload['iter']) && $payload['iter'] >= 1 && $payload['iter'] <= 10_000_000
        && in_array($payload['pwd'], [0, 1, true, false], true);
}

// How many times a secret may be read, from what the request asks: null for no
// limit, false for what makes no sense. "burn" is the older way to ask for one.
function read_limit(bool $burn, mixed $reads): int|false|null
{
    if ($reads !== null && (!is_int($reads) || $reads < 1 || $reads > 100)) {
        return false;
    }
    if ($burn) {
        return $reads === null || $reads === 1 ? 1 : false;
    }
    return $reads;
}
