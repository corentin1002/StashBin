#!/usr/bin/env php
<?php
// Creates a secret from a script, and prints the link that reads it.
//
//   export STASHBIN_URL=https://stash.example.com
//   read -rs STASHBIN_TOKEN; export STASHBIN_TOKEN # asks for it, out of the history
//   printf %s "$secret" | php stash.php [--expire=1d] [--burn] [--reads=3] [--json]
//   php stash.php --burn                           # asks for the secret, which shows
//   php stash.php --file=report.pdf [--file=key.pem]
//   printf %s "$secret" | php stash.php --encrypt [--expire=1d] [--burn] [--reads=3] > secret.json
//
//   --expire=WHEN  1h, 1d, 1w or 1m (unless the instance decides otherwise), or
//                  a date, a time and its zone: 2027-01-31T18:00+01:00
//   --burn         destroyed as soon as it is read
//   --reads=N      destroyed at the Nth reading, from 1 to 100
//   --file=PATH    attaches this file, up to 50 of them; no text is then read
//   --stdin        with --file, sends the text of the standard input as well
//   --generate=N   makes up a password of N characters, from 12 to 64, which the reader
//                  will have to type, and gives it with the link
//   --json         prints {"link", "delete_link"} rather than the link alone, and
//                  "password" when it was made up
//   --encrypt      sends nothing: prints the request for curl to send, and on
//                  the error output the key, which goes after the # of the link
//   --help         prints this
//
// In a terminal, the link comes with its QR code, for a phone to scan. A program
// that reads the output gets the link alone: a password made up here goes to the
// error output.
//
// Without a token, STASHBIN_USER and STASHBIN_PASS name an account instead.
//
// STASHBIN_SECRET_PASS, when set, is a password of your own, which the reader will have
// to type.
// Passwords come from the environment because any user of the machine can read
// the arguments of a command.
//
// The secret is encrypted here, files and their names included: the server never
// receives them, nor the key. This file stands on its own, so that it can be
// copied anywhere PHP is. stash.py and stash.ps1 do the same without PHP.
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
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('PHP cannot encrypt here: it needs its "openssl" extension.');
    }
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

// Shows the server that one holds the link, without saying its key: a damaged link
// then destroys nothing.
function proof_of_link(string $urlKey): string
{
    return base64url(hash('sha256', 'stashbin:link' . $urlKey, true));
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

// What the banner of this file says: a single source.
function help(): string
{
    preg_match('~^(?://.*\n)+~m', (string) file_get_contents(__FILE__), $m);
    return (string) preg_replace('~^// ?~m', '', $m[0]);
}

// The lifetime asked for, as the API takes it. The zone is required: PHP does not
// know the one of the machine, and a guess could be hours off.
function lifetime(string $when): array
{
    if (preg_match('/^\d{4}-/', $when) !== 1) {
        return ['expire' => $when];
    }
    $form = '/^(\d{4}-\d\d-\d\d)T(\d\d:\d\d)(:\d\d)?(Z|[+-]\d\d:\d\d)$/D';
    $at = preg_match($form, $when, $m) === 1
        ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP', "$m[1] $m[2]" . ($m[3] ?: ':00') . $m[4])
        : false;
    // PHP reads the 31st of February as a day of March: written back, it differs.
    if ($at === false || $at->format('Y-m-d H:i') !== "$m[1] $m[2]") {
        throw new RuntimeException('A date is written with its time and zone: --expire=2027-01-31T18:00+01:00');
    }
    return ['expire' => 'custom', 'expires_at' => $at->getTimestamp()];
}

// @return array{int,array} status, and the decoded answer
function send_once(string $url, string $authorization, array $body): array
{
    // The first warning gives the cause; the last one, that it failed.
    $cause = '';
    set_error_handler(static function (int $level, string $message) use (&$cause): bool {
        $cause = $cause !== '' ? $cause : trim((string) preg_replace('/^fopen\(.*?\): |\s+/', ' ', $message));
        return true;
    });
    $stream = fopen($url, 'r', false, stream_context_create(['http' => [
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
    restore_error_handler();
    if ($stream === false) {
        throw new RuntimeException("Could not reach $url: $cause");
    }
    $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
    preg_match('/^HTTP\/\S+ (\d+)/', (string) ($headers[0] ?? ''), $m);
    if (($m[1][0] ?? '') === '3') {
        $to = trim(substr(implode('', preg_grep('/^Location:/i', $headers)), strlen('Location:')));
        return [(int) $m[1], ['error' => "this address leads to $to, which STASHBIN_URL should name"]];
    }
    $answer = json_decode((string) stream_get_contents($stream), true);
    return [(int) ($m[1] ?? 0), is_array($answer) ? $answer : []];
}

// Tries twice: thanks to idempotency_key, a secret whose link was lost on its way
// is found again rather than created twice.
function send(string $url, string $authorization, array $body): array
{
    try {
        [$status, $answer] = send_once($url, $authorization, $body);
        if ($answer !== [] || ($status >= 300 && $status < 500)) {
            return [$status, $answer];
        }
    } catch (RuntimeException) {
    }
    sleep(1);
    return send_once($url, $authorization, $body);
}

// By version of QR code, starting at 1, at error correction level L: bytes of data,
// bytes of correction in each block, blocks, and where the small marks are.
const QR = [
    1 => [19, 7, 1, []], [34, 10, 1, [6, 18]], [55, 15, 1, [6, 22]], [80, 20, 1, [6, 26]], [108, 26, 1, [6, 30]],
    [136, 18, 2, [6, 34]], [156, 20, 2, [6, 22, 38]], [194, 24, 2, [6, 24, 42]], [232, 30, 2, [6, 26, 46]], [274, 18, 4, [6, 28, 50]],
];
const QR_VERSION = [7 => 0x07C94, 0x085BC, 0x09A99, 0x0A4D3];
const QR_FORMAT = 0x77C4; // level L, mask 0

// In GF(256), modulo x^8 + x^4 + x^3 + x^2 + 1.
function multiply(int $a, int $b): int
{
    for ($product = 0; $b > 0; $b >>= 1) {
        $product ^= $b & 1 ? $a : 0;
        $a = ($a << 1) ^ ($a & 0x80 ? 0x11D : 0);
    }
    return $product;
}

function qr_correction(array $block, int $size): array
{
    $divisor = [...array_fill(0, $size - 1, 0), 1];
    for ($i = 0, $root = 1; $i < $size; $i++, $root = multiply($root, 2)) {
        foreach ($divisor as $j => $term) {
            $divisor[$j] = multiply($term, $root) ^ ($divisor[$j + 1] ?? 0);
        }
    }
    $rest = array_fill(0, $size, 0);
    foreach ($block as $byte) {
        $factor = $byte ^ array_shift($rest);
        $rest[] = 0;
        foreach ($divisor as $j => $by) {
            $rest[$j] ^= multiply($by, $factor);
        }
    }
    return $rest;
}

// The QR code of a text, two rows to a line, or nothing if it is too long.
//
// A smaller version of public/assets/js/qr.js: the lowest level of correction, for
// the code to fit a terminal, and always the same mask, which the random part of a
// link makes as good as another.
//
// @return list<string>
function qr_lines(string $text): array
{
    $version = 1;
    while (isset(QR[$version]) && strlen($text) + ($version < 10 ? 2 : 3) > QR[$version][0]) {
        $version++;
    }
    if (!isset(QR[$version])) {
        return [];
    }
    [$room, $correction, $count, $marks] = QR[$version];
    $bits = '0100' . sprintf($version < 10 ? '%08b' : '%016b', strlen($text));
    foreach (unpack('C*', $text) as $byte) {
        $bits .= sprintf('%08b', $byte);
    }
    $filled = array_map('bindec', str_split($bits . '0000', 8));
    for ($i = 0; count($filled) < $room; $i++) {
        $filled[] = $i % 2 === 0 ? 0xEC : 0x11;
    }
    $blocks = [];
    for ($i = $start = 0; $i < $count; $i++) {
        $length = intdiv($room, $count) + ($i >= $count - $room % $count ? 1 : 0);
        $blocks[] = array_slice($filled, $start, $length);
        $start += $length;
    }
    $stream = '';
    foreach ([$blocks, array_map(static fn (array $block): array => qr_correction($block, $correction), $blocks)] as $rows) {
        foreach (array_keys(end($rows)) as $i) {
            foreach ($rows as $row) {
                $stream .= isset($row[$i]) ? sprintf('%08b', $row[$i]) : '';
            }
        }
    }

    $size = $version * 4 + 17;
    $grid = [];
    $put = static function (int $x, int $y, bool $dark) use (&$grid, $size): void {
        if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
            $grid[$y][$x] = $dark;
        }
    };
    for ($i = 0; $i < $size; $i++) {
        $put(6, $i, $i % 2 === 0);
        $put($i, 6, $i % 2 === 0);
    }
    foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
        for ($dx = -4; $dx <= 4; $dx++) {
            for ($dy = -4; $dy <= 4; $dy++) {
                $put($cx + $dx, $cy + $dy, !in_array(max(abs($dx), abs($dy)), [2, 4], true));
            }
        }
    }
    foreach ($marks as $cx) {
        foreach ($marks as $cy) {
            // The three corners that already hold a larger mark.
            if (in_array([$cx, $cy], [[6, 6], [6, end($marks)], [end($marks), 6]], true)) {
                continue;
            }
            for ($dx = -2; $dx <= 2; $dx++) {
                for ($dy = -2; $dy <= 2; $dy++) {
                    $put($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }
    for ($i = 0; $i < 15; $i++) {
        $dark = (QR_FORMAT >> $i & 1) === 1;
        $put($i < 8 ? 8 : ($i === 8 ? 7 : 14 - $i), $i < 8 ? ($i < 6 ? $i : $i + 1) : 8, $dark);
        $put($i < 8 ? $size - 1 - $i : 8, $i < 8 ? 8 : $size - 15 + $i, $dark);
    }
    $put(8, $size - 8, true);
    for ($i = 0; $i < 18 && isset(QR_VERSION[$version]); $i++) {
        $dark = (QR_VERSION[$version] >> $i & 1) === 1;
        $put($size - 11 + $i % 3, intdiv($i, 3), $dark);
        $put(intdiv($i, 3), $size - 11 + $i % 3, $dark);
    }

    $used = 0;
    foreach ([...range($size - 1, 8, -2), 5, 3, 1] as $right) {
        for ($step = 0; $step < $size; $step++) {
            $y = (($right + 1) & 2) === 0 ? $size - 1 - $step : $step;
            foreach ([$right, $right - 1] as $x) {
                if (!isset($grid[$y][$x])) {
                    $grid[$y][$x] = (($stream[$used++] ?? '0') === '1') !== (($x + $y) % 2 === 0);
                }
            }
        }
    }

    $lines = [];
    // Four empty modules all around, which readers need.
    for ($y = -4; $y < $size + 4; $y += 2) {
        $line = '';
        for ($x = -4; $x < $size + 4; $x++) {
            $line .= [' ', "\u{2580}", "\u{2584}", "\u{2588}"][($grid[$y][$x] ?? false ? 1 : 0) + ($grid[$y + 1][$x] ?? false ? 2 : 0)];
        }
        $lines[] = $line;
    }
    return $lines;
}

// Black on white whatever the colours of the terminal, or phones would not read it.
function show_code(string $link): void
{
    $lines = qr_lines($link);
    $columns = PHP_OS_FAMILY !== 'Windows' && preg_match('/^\d+ ([1-9]\d*)$/', trim((string) @shell_exec('stty size 2>/dev/null </dev/tty')), $m) === 1
        ? (int) $m[1]
        : 80;
    if ($lines === [] || preg_match_all('/./u', $lines[0]) > $columns) {
        return;
    }
    echo "\n";
    foreach ($lines as $line) {
        echo "\e[38;5;16;48;5;231m$line\e[0m\n";
    }
}

// What newPassword() does in public/assets/js/password.js. Without what is mistaken
// for something else: i, l, o, 0, 1 and the capitals alike.
function new_password(int $size): string
{
    $kinds = ['abcdefghjkmnpqrstuvwxyz', 'ABCDEFGHJKMNPQRSTUVWXYZ', '23456789'];
    $all = implode('', $kinds);
    do {
        $made = '';
        while (strlen($made) < $size) {
            $made .= $all[random_int(0, strlen($all) - 1)];
        }
    } while (array_filter($kinds, static fn (string $kind): bool => strpbrk($made, $kind) === false) !== []);
    return $made;
}

// @param bool $wanted the text is asked for, although there are files
function read_text(bool $files, bool $wanted): string
{
    $typed = stream_isatty(STDIN);
    if ($files && $typed) {
        return '';
    }
    if ($files && !$wanted) {
        // In a loop that reads a list, what is there is the rest of the list, and not
        // for whoever receives this file.
        [$read, $write, $except] = [[STDIN], null, null];
        if (@stream_select($read, $write, $except, 5) === 0) {
            fwrite(STDERR, "Waiting for the standard input to end. To leave it out: < /dev/null\n");
        }
        if ((string) fread(STDIN, 1) !== '') {
            throw new RuntimeException('There is something on the standard input: --stdin sends it as the text, < /dev/null leaves it out.');
        }
        return '';
    }
    // At a keyboard, nobody would know that a text is being waited for.
    if ($typed) {
        fwrite(STDERR, "Type the secret, press Enter, then Ctrl-D.\n");
    }
    $text = (string) stream_get_contents(STDIN);
    // Windows puts a mark before the text, which nobody sees and a password would keep.
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    if (!preg_match('//u', $text)) {
        throw new RuntimeException('The secret is not UTF-8 text. To send it as it is, use --file.');
    }
    // The Enter that was asked for is not part of it.
    return $typed ? (string) preg_replace('/\r?\n\z/', '', $text) : $text;
}

function main(array $arguments): int
{
    $generate = null;
    $body = $paths = [];
    $json = $encryptOnly = $stdin = false;
    while ($arguments !== []) {
        $argument = array_shift($arguments);
        // "--reads 3" is the same as "--reads=3".
        if (in_array($argument, ['--expire', '--reads', '--file', '--generate'], true)) {
            if ($arguments === []) {
                throw new RuntimeException("$argument needs a value.");
            }
            $argument .= '=' . array_shift($arguments);
        }
        if ($argument === '--help' || $argument === '-h') {
            echo help();
            return 0;
        } elseif ($argument === '--burn') {
            $body['burn'] = true;
        } elseif (str_starts_with($argument, '--reads=')) {
            $reads = substr($argument, strlen('--reads='));
            if (preg_match('/^([1-9]\d?|100)$/D', $reads) !== 1) {
                throw new RuntimeException('--reads takes a whole number, from 1 to 100.');
            }
            $body['max_reads'] = (int) $reads;
        } elseif (str_starts_with($argument, '--generate=')) {
            $generate = substr($argument, strlen('--generate='));
            if (preg_match('/^(1[2-9]|[2-5]\d|6[0-4])$/D', $generate) !== 1) {
                throw new RuntimeException('--generate takes a number of characters, from 12 to 64.');
            }
        } elseif ($argument === '--json') {
            $json = true;
        } elseif ($argument === '--stdin') {
            $stdin = true;
        } elseif ($argument === '--encrypt') {
            $encryptOnly = true;
        } elseif (str_starts_with($argument, '--file=')) {
            $paths[] = substr($argument, strlen('--file='));
        } elseif (str_starts_with($argument, '--expire=')) {
            $body = lifetime(substr($argument, strlen('--expire='))) + $body;
        } else {
            throw new RuntimeException("Unknown option: $argument. See --help.");
        }
    }

    $url = rtrim(trim((string) getenv('STASHBIN_URL')), '/');
    $local = preg_match('#^http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(/|$)#i', $url) === 1;
    if (!$encryptOnly && !$local && stripos($url, 'https://') !== 0) {
        throw new RuntimeException('STASHBIN_URL must be an https:// address: a password is sent there.');
    }

    $password = (string) getenv('STASHBIN_SECRET_PASS');
    if ($generate !== null && $password !== '') {
        throw new RuntimeException('Either --generate or STASHBIN_SECRET_PASS: a secret has one password.');
    }
    if ($generate !== null && $encryptOnly) {
        throw new RuntimeException('--encrypt takes the password from STASHBIN_SECRET_PASS, not from --generate.');
    }
    if ($generate !== null) {
        $password = new_password((int) $generate);
    }

    if (count($paths) > 50) {
        throw new RuntimeException('Too many files: 50 at most.');
    }
    $files = array_map('attach', $paths);
    $text = read_text($files !== [], $stdin);
    if ($text === '' && $files === []) {
        throw new RuntimeException('The secret is read from standard input, as UTF-8 text.');
    }

    $urlKey = random_bytes(32);
    $body['idempotency_key'] = base64url(random_bytes(16));
    $body['link_proof'] = proof_of_link($urlKey);
    $body['payload'] = encrypt($text, $files, $password, $urlKey, random_bytes(16), random_bytes(12));
    if ($encryptOnly) {
        echo json_encode($body, JSON_THROW_ON_ERROR), "\n";
        fwrite(STDERR, base64url($urlKey) . "\n");
        return 0;
    }
    $token = trim((string) getenv('STASHBIN_TOKEN'));
    if (preg_match('/[^!-~]/', $token) === 1) {
        throw new RuntimeException('STASHBIN_TOKEN holds a character that no token has.');
    }
    $authorization = $token !== ''
        ? "Bearer $token"
        : 'Basic ' . base64_encode(getenv('STASHBIN_USER') . ':' . getenv('STASHBIN_PASS'));
    [$status, $answer] = send("$url/api.php", $authorization, $body);
    if ($status !== 201 || !isset($answer['id'], $answer['delete_token'])) {
        throw new RuntimeException("Refused (HTTP $status): " . ($answer['error'] ?? 'not an answer from StashBin'));
    }

    $link = "$url/view.php?id={$answer['id']}#" . base64url($urlKey);
    $madeUp = $generate === null ? [] : ['password' => $password];
    echo $json
        ? json_encode(['link' => $link, 'delete_link' => "$url/delete.php?id={$answer['id']}#{$answer['delete_token']}"]
            + $madeUp, JSON_UNESCAPED_SLASHES)
        : $link, "\n";
    if (!$json && $madeUp !== []) {
        fwrite(STDERR, "Password, to send another way than the link: $password\n");
    }
    if (!$json && stream_isatty(STDOUT)) {
        show_code($link);
    }
    return 0;
}

if (realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    // A trace shows the arguments of each call: the secret, and its password.
    ini_set('zend.exception_ignore_args', '1');
    // A file is held several times over; the server says what is too large.
    ini_set('memory_limit', '-1');
    try {
        exit(main(array_slice($argv, 1)));
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
