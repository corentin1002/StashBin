<?php
// What the server knows about a secret.
declare(strict_types=1);

group('The server cannot read the secrets');

test('the payload is stored as-is, with no decryption possible', function () use ($http, $token) {
    $marker = 'PLAINTEXTTHATMUSTNEVERAPPEAR';
    $payload = ['v' => 1, 'iv' => 'AAAA', 'salt' => 'BBBB', 'iter' => 310000, 'pwd' => 0,
                'ct' => base64_encode($marker)];
    $id = $http->createSecret(['payload' => $payload], $token)->json()['id'];

    $stored = db()->query('SELECT payload FROM pastes WHERE id = ' . db()->quote($id))->fetchColumn();
    // The server keeps the JSON container unchanged: it decodes nothing,
    // derives no key, and has no way of obtaining the plaintext.
    assert_eq($payload, json_decode((string) $stored, true), 'payload kept without transformation');
    assert_not_contains($marker, (string) $stored, 'no server-side decryption');
});

test('the database has no room for a key, a password or a description', function () {
    // An exact list: a column added here has to be justified here. "seq" is
    // MariaDB's insertion order.
    $known = ['burn', 'created', 'delete_hash', 'expires', 'gone', 'gone_cause', 'id', 'link_hash', 'owner_id', 'payload', 'pwd', 'reads_left'];
    $columns = array_values(array_diff(table_columns(db(), 'pastes'), ['seq']));
    sort($columns);
    assert_eq($known, $columns, 'what is kept about a secret');
});

test('the deletion token is stored hashed, never in the clear', function () use ($http, $token) {
    $d = $http->createSecret([], $token)->json();
    $stored = db()->query('SELECT delete_hash FROM pastes WHERE id = ' . db()->quote($d['id']))->fetchColumn();
    assert_true($stored !== $d['delete_token'], 'the raw token is not in the database');
    assert_eq(hash('sha256', $d['delete_token']), $stored, 'SHA-256 digest recorded');
});

test('account passwords are hashed with a recognised algorithm', function () {
    $hash = (string) db()->query("SELECT pass_hash FROM users WHERE pass_hash <> '' LIMIT 1")->fetchColumn();
    assert_matches('/^\$(2y|argon2i?d?)\$/', $hash, 'bcrypt or argon2, never plaintext or MD5');
    $info = password_get_info($hash);
    assert_true($info['algo'] !== null && $info['algo'] !== '0', 'algorithm recognised by PHP');
});
