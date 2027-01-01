<?php
// Secrets the server encrypts for a program: off by default, and leaving nothing.
declare(strict_types=1);

group('Creation by a program — encrypted by the server');

$asking = static fn (string $address, array $body, array $headers = []): Response
    => (new Http($address))->post('/api.php', json_encode($body), $headers + [
        'Authorization' => 'Basic ' . base64_encode("$user:$pass"),
        'Content-Type' => 'application/json',
    ]);
$encrypting = static fn (callable $use) => with_instance(['STASHBIN_SERVER_ENCRYPTION' => '1'], $use);

test('the server refuses to be sent a secret in the clear, unless told otherwise', function () use ($asking, $base) {
    $res = $asking($base, ['secret' => 'hunter2']);
    assert_eq(403, $res->status, 'refused by default');
    assert_eq('encryption_disabled', $res->json()['code'], 'stable code');
});

test('it encrypts exactly as the browser does', function () {
    $vector = json_decode((string) file_get_contents(ROOT . '/tests/vector.json'), true);
    $bytes = static fn (string $text): string => (string) base64_decode(strtr($text, '-_', '+/'));
    assert_eq([$vector['payload'], $vector['urlKey'], $vector['linkProof']], encrypt_secret(
        $vector['text'],
        $vector['password'],
        $bytes($vector['urlKey']),
        $bytes($vector['payload']['salt']),
        $bytes($vector['payload']['iv'])
    ), 'same bytes for the same random values');
    assert_eq(0, encrypt_secret('x', '')[0]['pwd'], 'no password: the reader must not be asked for one');
});

test('clients/stash.php draws everything again for each secret', function () {
    $once = static function (): array {
        $process = proc_open([PHP_BINARY, ROOT . '/clients/stash.php', '--encrypt'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], 'same text');
        fclose($pipes[0]);
        $payload = json_decode((string) stream_get_contents($pipes[1]), true)['payload'];
        $key = trim((string) stream_get_contents($pipes[2]));
        assert_eq([0, 43], [proc_close($process), strlen($key)], 'encrypted');
        return ['iv' => $payload['iv'], 'salt' => $payload['salt'], 'ct' => $payload['ct'], 'key' => $key];
    };
    [$one, $two] = [$once(), $once()];
    foreach ($one as $part => $value) {
        assert_true($value !== $two[$part], "$part is new");
    }
});

test('one call gives a link that opens the secret, and nothing of it is kept', function () use ($asking, $encrypting) {
    $encrypting(static function (string $address) use ($asking): void {
        $secret = 'MARKER-éà "quoted" ' . bin2hex(random_bytes(8));
        $res = $asking($address, ['secret' => $secret, 'password' => 'MARKER-shared', 'expire' => '1d', 'burn' => true]);
        assert_eq(201, $res->status, $res->body);
        $link = $res->json()['link'];
        assert_matches('~^' . preg_quote($address, '~') . '/view\.php\?id=[\w-]{16}#[\w-]{43}$~', $link, 'the whole link');
        [$before, $urlKey] = explode('#', $link);
        $id = substr($before, -16);

        $row = find_paste($id);
        assert_not_contains('MARKER', json_encode($row), 'no text in the database');
        assert_not_contains($urlKey, json_encode($row), 'nor the key');
        assert_eq([1, 1], [(int) $row['burn'], (int) $row['pwd']], 'its options are kept');
        assert_eq(hash('sha256', link_proof(base64_decode(strtr($urlKey, '-_', '+/')))), $row['link_hash'], 'protected from a damaged link');
        assert_true(abs($row['expires'] - time() - 86400) < 30, 'and its lifetime');
        $places = [sys_get_temp_dir(), dirname((string) (getenv('STASHBIN_DB') ?: '/var/lib/stashbin/x'))];
        exec('grep -rlaF -e MARKER- -e ' . escapeshellarg($urlKey) . ' ' . implode(' ', array_map('escapeshellarg', $places)) . ' 2>/dev/null', $found);
        assert_eq([], $found, 'nothing left on the disk');

        $payload = json_decode($row['payload'], true);
        $bytes = static fn (string $text): string => (string) base64_decode(strtr($text, '-_', '+/'));
        $key = hash_pbkdf2('sha256', $bytes($urlKey) . 'MARKER-shared', $bytes($payload['salt']), $payload['iter'], 32, true);
        $sealed = $bytes($payload['ct']);
        assert_eq($secret, openssl_decrypt(
            substr($sealed, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $bytes($payload['iv']), substr($sealed, -16)
        ), 'the text, to the byte');
    });
});

test('the link is over HTTPS, whatever the server was told', function () use ($asking, $encrypting) {
    $encrypting(static function (string $address) use ($asking): void {
        $link = $asking($address, ['secret' => 'x'], ['Host' => 'stash.example'])->json()['link'];
        assert_true(str_starts_with($link, 'https://stash.example/view.php?id='), $link);
    });
    with_instance(['STASHBIN_SERVER_ENCRYPTION' => '1', 'STASHBIN_PUBLIC_URL' => 'https://example.org/stash'], static function (string $address) use ($asking): void {
        $link = $asking($address, ['secret' => 'x'], ['Host' => 'inside'])->json()['link'];
        assert_true(str_starts_with($link, 'https://example.org/stash/view.php?id='), $link);
    });
});

test('visitors are told when the server may encrypt, and only then', function () use ($encrypting, $base) {
    $sentence = t('about.server_encryption', [], 'fr');
    assert_not_contains($sentence, html_entity_decode((new Http($base))->get('/about.php')->body, ENT_QUOTES), 'by default');
    $encrypting(static function (string $address) use ($sentence): void {
        assert_contains($sentence, html_entity_decode((new Http($address))->get('/about.php')->body, ENT_QUOTES), 'when allowed');
    });
});

test('what cannot be encrypted without a trace, or at all, is refused', function () use ($asking, $encrypting) {
    $encrypting(static function (string $address) use ($asking): void {
        assert_true(CLEAR_REQUEST_MAX < 16384, 'well under what PHP keeps in memory');
        $size = CLEAR_REQUEST_MAX - strlen(json_encode(['secret' => '']));
        assert_eq(201, $asking($address, ['secret' => str_repeat('a', $size)])->status, 'at the limit');
        assert_eq(413, $asking($address, ['secret' => str_repeat('a', $size + 1)])->status, 'above it, PHP could use a file');
        foreach ([['secret' => ''], ['secret' => 12], ['secret' => ['x']], ['secret' => 'x', 'password' => 12], ['secret' => 'x', 'link_proof' => link_proof('mine')]] as $body) {
            assert_eq(400, $asking($address, $body)->status, json_encode($body));
        }
        assert_eq(401, $asking($address, ['secret' => 'x'], ['Authorization' => 'Basic ' . base64_encode('nobody:x')])->status, 'an account is still required');
    });
    db()->exec('DELETE FROM login_attempts');
});

test('a password beside a payload is refused: it would protect nothing (400)', function () use ($asking, $encrypting, $base) {
    $payload = ['v' => 1, 'iv' => 'A', 'salt' => 'B', 'iter' => 310000, 'pwd' => 0, 'ct' => 'C'];
    $res = $asking($base, ['payload' => $payload, 'password' => 'shared']);
    assert_eq([400, 'bad_request'], [$res->status, $res->json()['code']], 'refused');
    assert_contains('secret', $res->json()['error'], 'and why');
    $encrypting(static function (string $address) use ($asking, $payload): void {
        assert_eq(400, $asking($address, ['payload' => $payload, 'secret' => 'x'])->status, 'nor both contents at once');
    });
});

test('a secret sent in the clear takes no idempotency key: its link could not be given twice (400)', function () use ($asking, $encrypting) {
    $encrypting(static function (string $address) use ($asking): void {
        $res = $asking($address, ['secret' => 'x', 'idempotency_key' => random_token(16)]);
        assert_eq([400, 'bad_request'], [$res->status, $res->json()['code']], 'refused');
        assert_contains('payload', $res->json()['error'], 'and why');
    });
});

test('our own pages can never send a secret in the clear', function () use ($encrypting, $user, $pass) {
    $encrypting(static function (string $address) use ($user, $pass): void {
        $http = new Http($address);
        $token = $http->login($user, $pass);
        assert_eq(400, $http->createSecret(['raw' => ['secret' => 'x']], $token)->status, 'a session is not a program');
    });
});
