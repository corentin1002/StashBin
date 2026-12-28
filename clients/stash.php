#!/usr/bin/env php
<?php
// Creates a secret from a script, and prints the link that reads it.
//
//   export STASHBIN_URL=https://stash.example.com STASHBIN_TOKEN=stash_…
//   printf %s "$secret" | php stash.php [--expire=1d] [--burn] [--reads=3] [--json]
//   php stash.php --file=report.pdf [--file=key.pem] < /dev/null
//   printf %s "$secret" | php stash.php --encrypt [--expire=1d] [--burn] [--reads=3] > secret.json
//
//   --expire=KEY   1h, 1d, 1w, 1m or never (the instance decides otherwise)
//   --burn         destroyed as soon as it is read
//   --reads=N      destroyed at the Nth reading, from 1 to 100
//   --file=PATH    attaches this file, up to 50 of them; the text may then be empty
//   --json         prints {"link", "delete_link"} rather than the link alone
//   --encrypt      sends nothing: prints the request for curl to send, and on
//                  the error output the key, which goes after the # of the link
//
// Without a token, STASHBIN_USER and STASHBIN_PASS name an account instead.
//
// STASHBIN_SECRET_PASS, when set, is a password the reader will have to type.
// Passwords come from the environment because any user of the machine can read
// the arguments of a command.
//
// The secret is encrypted here, files and their names included: the server never
// receives them, nor the key. This file stands on its own, so that it can be
// copied anywhere PHP is.
declare(strict_types=1);

const ITERATIONS = 600000;

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

// What seal() does in public/assets/js/content.js: a header with the text and the
// list of files, then their bytes. Always, even without a file: another format for
// those would tell the server which secrets hold one. The three random values are
// arguments only so that a test can check the result byte for byte.
//
// @param list<array{name:string,bytes:string}> $files
function encrypt(string $text, array $files, string $password, string $urlKey, string $salt, string $iv): array
{
    $list = array_map(static fn (array $file): array => ['name' => $file['name'], 'size' => strlen($file['bytes'])], $files);
    $header = json_encode(['text' => $text, 'files' => $list], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $content = pack('N', strlen($header)) . $header . implode('', array_column($files, 'bytes'));

    $key = hash_pbkdf2('sha256', $urlKey . $password, $salt, ITERATIONS, 32, true);
    $ciphertext = openssl_encrypt($content, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'stashbin:3');
    if ($ciphertext === false) {
        throw new RuntimeException('OpenSSL could not encrypt.');
    }
    return [
        'v' => 3,
        'iv' => base64url($iv),
        'salt' => base64url($salt),
        'iter' => ITERATIONS,
        'pwd' => $password === '' ? 0 : 1,
        'ct' => base64url($ciphertext . $tag),
    ];
}

// @return array{name:string,bytes:string}
function attach(string $path): array
{
    $bytes = is_file($path) ? @file_get_contents($path) : false;
    if ($bytes === false) {
        throw new RuntimeException("Could not read the file: $path");
    }
    if ($bytes === '') {
        throw new RuntimeException("This file is empty: $path");
    }
    // Not basename(), which loses accents where the locale has none.
    $parts = explode('/', str_replace(DIRECTORY_SEPARATOR, '/', $path));
    $name = end($parts);
    if (!preg_match('//u', $name)) {
        throw new RuntimeException("The name of this file is not UTF-8: $path");
    }
    return ['name' => $name, 'bytes' => $bytes];
}

// @return array{int,array} status, and the decoded answer
function send(string $url, string $authorization, array $body): array
{
    $stream = @fopen($url, 'r', false, stream_context_create(['http' => [
        'method' => 'POST',
        'header' => [
            'Content-Type: application/json',
            "Authorization: $authorization",
        ],
        'content' => json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors' => true,
        // What identifies us is for this address, not for wherever it might point.
        'follow_location' => 0,
        'timeout' => 120,
    ]]));
    if ($stream === false) {
        throw new RuntimeException("Could not reach $url.");
    }
    preg_match('/^HTTP\/\S+ (\d+)/', (string) (stream_get_meta_data($stream)['wrapper_data'][0] ?? ''), $m);
    $answer = json_decode((string) stream_get_contents($stream), true);
    return [(int) ($m[1] ?? 0), is_array($answer) ? $answer : []];
}

function main(array $arguments): int
{
    $body = $paths = [];
    $json = $encryptOnly = false;
    foreach ($arguments as $argument) {
        if ($argument === '--burn') {
            $body['burn'] = true;
        } elseif (preg_match('/^--reads=(\d{1,3})$/D', $argument, $m) === 1) {
            $body['max_reads'] = (int) $m[1];
        } elseif ($argument === '--json') {
            $json = true;
        } elseif ($argument === '--encrypt') {
            $encryptOnly = true;
        } elseif (str_starts_with($argument, '--file=')) {
            $paths[] = substr($argument, strlen('--file='));
        } elseif (str_starts_with($argument, '--expire=')) {
            $body['expire'] = substr($argument, strlen('--expire='));
        } else {
            throw new RuntimeException("Unknown option: $argument");
        }
    }

    $url = rtrim((string) getenv('STASHBIN_URL'), '/');
    $local = preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|$)#', $url) === 1;
    if (!$encryptOnly && !$local && !str_starts_with($url, 'https://')) {
        throw new RuntimeException('STASHBIN_URL must be an https:// address: a password is sent there.');
    }

    if (count($paths) > 50) {
        throw new RuntimeException('Too many files: 50 at most.');
    }
    $files = array_map('attach', $paths);
    // At a keyboard, nobody would know that a text is being waited for.
    $text = $files !== [] && stream_isatty(STDIN) ? '' : (string) stream_get_contents(STDIN);
    if (($text === '' && $files === []) || !preg_match('//u', $text)) {
        throw new RuntimeException('The secret is read from standard input, as UTF-8 text.');
    }

    $urlKey = random_bytes(32);
    $body['payload'] = encrypt($text, $files, (string) getenv('STASHBIN_SECRET_PASS'), $urlKey, random_bytes(16), random_bytes(12));
    if ($encryptOnly) {
        echo json_encode($body, JSON_THROW_ON_ERROR), "\n";
        fwrite(STDERR, base64url($urlKey) . "\n");
        return 0;
    }
    $token = (string) getenv('STASHBIN_TOKEN');
    $authorization = $token !== ''
        ? "Bearer $token"
        : 'Basic ' . base64_encode(getenv('STASHBIN_USER') . ':' . getenv('STASHBIN_PASS'));
    [$status, $answer] = send("$url/api.php", $authorization, $body);
    if ($status !== 201 || !isset($answer['id'], $answer['delete_token'])) {
        throw new RuntimeException("Refused (HTTP $status): " . ($answer['error'] ?? 'not an answer from StashBin'));
    }

    $link = "$url/view.php?id={$answer['id']}#" . base64url($urlKey);
    echo $json
        ? json_encode(['link' => $link, 'delete_link' => "$url/delete.php?id={$answer['id']}#{$answer['delete_token']}"], JSON_UNESCAPED_SLASHES)
        : $link, "\n";
    return 0;
}

if (realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        exit(main(array_slice($argv, 1)));
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
