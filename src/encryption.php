<?php
// The one case where the server encrypts: a program that asked for it, on an
// instance that allows it. What it is given is never written anywhere.
declare(strict_types=1);

// The largest request that may carry a secret in the clear. PHP keeps a body in
// memory up to 16 KiB and spills the rest into a temporary file, as web servers
// do: under this, nothing of the secret reaches a disk. What is over 16 KiB has
// already been there by the time we refuse it.
const CLEAR_REQUEST_MAX = 8192;

// Off unless the setting is literally true: a mistake in the file must not have
// the server start receiving secrets.
function server_encryption(array $config): bool
{
    return api_open($config) && ($config['server_encryption'] ?? false) === true;
}

function to_base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

// Shows that one holds a link, without saying its key: 256 random bits cannot be
// found back from this. Of the key alone, never of the password, which could be.
function link_proof(string $urlKey): string
{
    return to_base64url(hash('sha256', 'stashbin:link' . $urlKey, true));
}

// The first format, which decryptPayload() opens in public/assets/js/crypto.js. The
// random values are arguments only so that a test can check the result byte for byte.
//
// @return array{array,string,string} the payload, the key that goes into the link, and
//                                    the proof that one holds it
function encrypt_secret(string $text, string $password, ?string $urlKey = null, ?string $salt = null, ?string $iv = null): array
{
    $urlKey ??= random_bytes(32);
    $salt ??= random_bytes(16);
    $iv ??= random_bytes(12);
    $iterations = 600000;
    $key = hash_pbkdf2('sha256', $urlKey . $password, $salt, $iterations, 32, true);
    $ciphertext = openssl_encrypt($text, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ciphertext === false) {
        throw new RuntimeException('OpenSSL could not encrypt.');
    }
    return [[
        'v' => 1,
        'iv' => to_base64url($iv),
        'salt' => to_base64url($salt),
        'iter' => $iterations,
        'pwd' => $password === '' ? 0 : 1,
        'ct' => to_base64url($ciphertext . $tag),
    ], to_base64url($urlKey), link_proof($urlKey)];
}
