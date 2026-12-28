<?php
// A provider that answers whatever tests/sso/answers.php asks it to, over HTTPS:
// Keycloak cannot be made to answer as others do, nor to answer nonsense.
//
//   php provider.php <folder>    certificate, answers and log are kept there
declare(strict_types=1);

[, $folder] = $argv;
$server = stream_socket_server('tls://127.0.0.1:9443', $code, $error, context: stream_context_create([
    'ssl' => ['local_cert' => "$folder/cert.pem", 'local_pk' => "$folder/key.pem"],
])) ?: exit("$error\n");

while (true) {
    $client = @stream_socket_accept($server, 3600);
    if ($client === false) {
        continue;
    }
    $head = '';
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        $head .= $line;
    }
    $length = preg_match('/^content-length: *(\d+)/mi', $head, $m) ? (int) $m[1] : 0;
    parse_str($length > 0 ? (string) stream_get_contents($client, $length) : '', $form);
    $name = 'discovery';
    if (str_starts_with($head, 'POST ')) {
        $name = $form['code'] ?? $form['refresh_token'] ?? '';
        file_put_contents("$folder/log", "$name\n", FILE_APPEND);
    }
    $file = "$folder/answer-" . preg_replace('/\W/', '_', $name);
    [$status, $body, $delay] = is_file($file) ? json_decode((string) file_get_contents($file), true) : [400, '{"error":"invalid_grant"}', 0];
    sleep($delay);
    fwrite($client, "HTTP/1.1 $status Answer\r\nContent-Type: application/json\r\nContent-Length: "
        . strlen($body) . "\r\nConnection: close\r\n\r\n$body");
    fclose($client);
}
