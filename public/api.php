<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();

$method = $_SERVER['REQUEST_METHOD'];

// --- Reading (public) -------------------------------------------------------
if ($method === 'GET') {
    $id = field($_GET, 'id');
    if (!valid_paste_id($id)) {
        json_error(400, 'invalid_id');
    }

    // Deletion links used to point here, and those already handed out still
    // do. They are sent to the page that asks first; nothing is ever deleted
    // by a GET, which any link preview sends.
    if (isset($_GET['delete'])) {
        header('Location: delete.php?id=' . $id . lang_param('&') . '#' . rawurlencode(field($_GET, 'delete')));
        exit;
    }

    $paste = find_paste($id);

    // An identifier that never existed: nothing to record, and nothing to say
    // beyond the same 404 a spent secret gets.
    if ($paste === null) {
        json_error(404, 'not_found');
    }

    // An expired secret is laid to rest on the spot rather than waiting for the
    // next creation to sweep the table.
    if ($paste['expires'] !== null && $paste['expires'] < time() && $paste['gone'] === null) {
        entomb($id, 'expired');
        $paste['gone'] = time();
    }

    if ($paste['gone'] !== null) {
        // A read attempt on a spent secret is worth recording: that is how a
        // creator learns their link was replayed after the fact. The metadata
        // probe counts here, and only here: view.php sends it before anything
        // else, so a reader arriving too late never gets as far as asking for
        // the payload.
        record_read($id, 'gone');
        json_error(404, 'not_found');
    }

    // A key damaged on its way, or an identifier found without its key, neither reads
    // a secret nor uses it up.
    $holds = opens_link($paste, $_SERVER['HTTP_X_LINK_PROOF'] ?? '');
    if ($holds === false) {
        json_error(403, 'wrong_link');
    }

    // Metadata probe: lets a confirmation be shown before a read-once paste is
    // consumed, and say that a password will be asked for: whoever does not have
    // it at hand would lose the secret.
    // "burn" is what this reading would do, the last one allowed included.
    $limited = $paste['reads_left'] !== null;
    if (isset($_GET['meta'])) {
        json_out(200, ['burn' => $paste['burn'] || $paste['reads_left'] === 1, 'pwd' => (bool) $paste['pwd']]
            + ($limited ? ['left' => $paste['reads_left']] : []));
    }

    // A page kept from before an update cannot read what newer ones write, or does
    // not prove it holds the link. It is told so while the secret is still there: serving it would destroy a
    // single-use one that nobody has read.
    $payload = json_decode($paste['payload'], true);
    $format = $payload['v'] ?? 1;
    if ($holds === null || ($format > 1 && (int) field($_GET, 'v') < $format)) {
        json_error(409, 'outdated_page');
    }

    // Claimed before it is served, never after: the payload below was read
    // before the claim wiped it, and only the reader whose claim succeeded may
    // hand it on. Whoever loses the race is told what a late arrival is told.
    $left = null;
    if ($paste['burn'] || $limited) {
        $left = $limited ? claim_read($id) : (claim_burned($id) ? 0 : null);
        if ($left === null) {
            record_read($id, 'gone');
            json_error(404, 'not_found');
        }
    }

    record_read($id, 'served');
    json_out(200, [
        'payload' => $payload,
        'burn' => $left === 0,
    ] + ($limited ? ['left' => $left] : []));
}

// --- Creation (authenticated, unless configured otherwise) ------------------
if ($method === 'POST') {
    // Our own pages always send this header. Without it the caller is a program,
    // which has neither session nor cookie: it names its account, or
    // shows a token, with each request. The order matters behind a web server with a Basic password of
    // its own, which the browser adds to everything it sends.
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
        $user = auth_enabled() ? token_owner($bearer) : null;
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
            error_log('StashBin: directory: ' . $e->getMessage());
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

    // The announced length too: past post_max_size, PHP hands over an empty body.
    $max = max_size();
    $raw = file_get_contents('php://input', length: $max + 4096);
    if (strlen($raw) > $max || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) {
        json_error(413, 'too_large');
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        json_error(400, 'bad_request', message: 'bad_json');
    }
    // Refused rather than ignored: with "max_read" for "max_reads", the secret
    // would be created without the limit, and nobody told.
    $unknown = unknown_field($body);
    if ($unknown !== null) {
        json_error(400, 'unknown_field', ['field' => $unknown, 'fields' => implode(', ', CREATION_FIELDS)]);
    }

    $key = $body['idempotency_key'] ?? null;
    if ($key !== null && !valid_idempotency_key($key)) {
        json_error(400, 'bad_request', ['field' => 'idempotency_key'], 'bad_field');
    }
    // With "secret", the key is ours to draw, and so is the proof.
    $proof = $body['link_proof'] ?? null;
    if ($proof !== null && (!valid_link_proof($proof) || isset($body['secret']))) {
        json_error(400, 'bad_request', ['field' => 'link_proof'], 'bad_field');
    }

    // A program may leave the encryption to us, where that is allowed. The key
    // is then handed back in the link, and forgotten with the text.
    $urlKey = null;
    if ($program && isset($body['secret'])) {
        if (!server_encryption(config())) {
            json_error(403, 'encryption_disabled');
        }
        if (strlen($raw) > CLEAR_REQUEST_MAX) {
            json_error(413, 'too_large');
        }
        $password = $body['password'] ?? '';
        foreach (['secret' => is_string($body['secret']) && $body['secret'] !== '', 'password' => is_string($password), 'payload' => !isset($body['payload'])] as $field => $valid) {
            if (!$valid) {
                json_error(400, 'bad_request', ['field' => $field], 'bad_field');
            }
        }
        // Encrypted anew each time, under a key we forget: the link of the first
        // attempt could not be given again.
        if ($key !== null) {
            json_error(400, 'bad_request', message: 'key_with_secret');
        }
        [$body['payload'], $urlKey, $proof] = encrypt_secret($body['secret'], $password);
    } elseif (isset($body['password'])) {
        // Whoever sends it believes the reader will be asked for it.
        json_error(400, 'bad_request', message: 'password_alone');
    }
    if (!isset($body['payload']) || !is_array($body['payload'])) {
        json_error(400, 'bad_request', message: 'nothing_to_store');
    }

    // The payload is opaque to us; we only check that it has the expected shape.
    $payload = $body['payload'];
    foreach (['v', 'iv', 'salt', 'iter', 'pwd', 'ct'] as $field) {
        if (!array_key_exists($field, $payload)) {
            json_error(400, 'incomplete_payload');
        }
    }
    if (!valid_payload($payload)) {
        json_error(400, 'bad_payload');
    }
    // A field we do not know may still hold what JSON cannot write back — 1e999
    // is read as infinity. Stored regardless, it left an empty payload behind a
    // 201: a secret lost the moment it was created.
    try {
        $stored = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        json_error(400, 'bad_payload');
    }

    // Neither guess is safe: "false" would destroy the secret, 1 would keep it.
    $burn = $body['burn'] ?? false;
    if (!is_bool($burn)) {
        json_error(400, 'bad_request', ['field' => 'burn'], 'bad_field');
    }
    $reads = read_limit($burn, $body['max_reads'] ?? null);
    if ($reads === false) {
        json_error(400, 'bad_reads');
    }

    // "custom" is not one of the configured lifetimes: it carries an instant of
    // the creator's own choosing, sent as a Unix timestamp.
    $rules = creation_rules(config());
    $expirations = config()['expirations'];
    $expireKey = $body['expire'] ?? $rules['default'];
    if ($expireKey !== 'custom' && isset($body['expires_at'])) {
        json_error(400, 'bad_expiry');
    }
    if ($expireKey === 'custom') {
        $expires = custom_expiry($body['expires_at'] ?? null, time());
        if ($expires === null) {
            json_error(400, 'bad_expiry');
        }
    } elseif (!is_string($expireKey) || !array_key_exists($expireKey, $expirations)) {
        json_error(400, 'unknown_expiration', ['choices' => implode(', ', [...array_keys($rules['lifetimes']), 'custom'])]);
    } else {
        $expires = $expirations[$expireKey] === null ? null : time() + $expirations[$expireKey];
    }

    $broken = broken_rule($rules, $reads, $expires, time());
    if ($broken !== null) {
        json_error(403, 'against_rules', $broken[1], $broken[0]);
    }

    run_purge('web');

    // What it returns is what was understood, so that a program can check it is
    // what it meant.
    $created = create_once(
        $key,
        $stored,
        reads: $reads,
        password: (bool) $payload['pwd'],
        expires: $expires,
        // Recorded so that the creator's list can exist at all. It is the only
        // thing the server learns about a secret beyond its lifetime: nothing
        // describes the content, not even a label.
        owner: $user === null ? null : (int) $user['id'],
        proof: $proof,
    );
    if ($created === null) {
        json_error(409, 'key_reused');
    }
    json_out(201, $created + ($urlKey === null ? [] : ['link' => base_url() . "view.php?id={$created['id']}#$urlKey"]));
}

json_error(405, 'method_not_allowed');
