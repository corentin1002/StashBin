<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();

$method = $_SERVER['REQUEST_METHOD'];

// --- Read (public) ----------------------------------------------------------
// The page has shown the secret, and no longer needs it kept. Only whoever holds the
// token of that reading can say so.
if ($method === 'POST' && isset($_GET['done'])) {
    $id = field($_GET, 'id');
    $paste = valid_paste_id($id) ? find_paste($id) : null;
    if ($paste !== null && resumes_reading($paste, reading_token())) {
        finish_reading($id);
    }
    json_out(200, []);
}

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
        if (clock_trusted(time())) {
            entomb($id, 'expired');
        }
        $paste = ['gone' => time(), 'payload' => ''] + $paste;
    }

    // Not another reading: the same one, whose answer never arrived.
    $again = static fn (array $paste): array => [
        'burn' => $paste['gone'] !== null,
    ] + ($paste['reads_left'] === null ? [] : ['left' => $paste['gone'] !== null ? 0 : $paste['reads_left']]);
    $reading = reading_token();
    if (resumes_reading($paste, $reading)) {
        json_out(200, (isset($_GET['meta'])
            ? ['pwd' => (bool) $paste['pwd'], 'resumed' => true]
            : ['payload' => json_decode($paste['payload'], true)]) + $again($paste));
    }

    if ($paste['gone'] !== null) {
        if ($paste['reading_hash'] !== null && $paste['reading_until'] < time()) {
            finish_reading($id);
        }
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
        $left = $limited ? claim_read($id, $reading) : (claim_burned($id, $reading) ? 0 : null);
        if ($left === null) {
            // Lost to this very reader, perhaps: a browser may send a request twice.
            $paste = find_paste($id);
            if ($paste !== null && resumes_reading($paste, $reading)) {
                json_out(200, ['payload' => $payload] + $again($paste));
            }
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
    [$program, $user] = creation_caller();

    // The announced length too: past post_max_size, PHP hands over an empty body.
    $max = max_size();
    $announced = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    // No more than that is asked for: PHP 8.1 sets the memory aside before it reads.
    $raw = $announced > $max ? '' : file_get_contents('php://input', length: ($announced > 0 ? $announced : $max) + 4096);
    if ($announced > $max || strlen($raw) > $max) {
        json_error(413, 'too_large');
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        json_error(400, 'bad_request', message: 'bad_json');
    }
    try {
        [$asked, $urlKey] = asked_secret($body, strlen($raw), $program);
    } catch (Refusal $no) {
        json_error($no->status, $no->name, $no->vars, $no->say);
    }

    run_purge('web');

    if (!enough_room(storage_room(), max_size())) {
        error_log('StashBin: no secret can be created, for want of room on the disk of the database.');
        json_error(507, 'storage_full');
    }

    // What it returns is what was understood, so that a program can check it is
    // what it meant.
    //
    // The owner is recorded so that the creator's list can exist at all. It is the
    // only thing the server learns about a secret beyond its lifetime: nothing
    // describes the content, not even a label.
    $created = create_once(...$asked, owner: $user === null ? null : (int) $user['id']);
    if ($created === null) {
        json_error(409, 'key_reused');
    }
    json_out(201, $created + ($urlKey === null ? [] : ['link' => base_url() . "view.php?id={$created['id']}#$urlKey"]));
}

json_error(405, 'method_not_allowed');
