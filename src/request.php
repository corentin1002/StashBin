<?php
// What the visitor sent, and where they are calling from.
declare(strict_types=1);

// A field of $_GET or $_POST, as text. PHP turns "id[]=x" into an array, which
// no caller here has any use for: it reads as an empty value, and is refused
// the way an empty value is, instead of stopping the request on a type error.
function field(array $source, string $name): string
{
    $value = $source[$name] ?? '';
    return is_string($value) ? $value : '';
}

// The name and password of an "Authorization: Basic" header (RFC 7617), or null.
// PHP has already decoded it, where the web server let it through: Apache hides
// it from PHP-FPM unless told "CGIPassAuth On".
//
// @return array{string,string}|null
function basic_credentials(): ?array
{
    return isset($_SERVER['PHP_AUTH_USER'])
        ? [(string) $_SERVER['PHP_AUTH_USER'], (string) ($_SERVER['PHP_AUTH_PW'] ?? '')]
        : null;
}

// The token of an "Authorization: Bearer" header (RFC 6750), or null. Apache's own
// module leaves it out of $_SERVER, where PHP has decoded nothing.
function bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? (function_exists('getallheaders') ? array_change_key_case(getallheaders())['authorization'] ?? '' : '');
    return preg_match('/^Bearer +(\S+) *$/Di', $header, $m) === 1 ? $m[1] : null;
}

// Whether the body is announced as JSON. No other site can have a browser send
// that without asking us first, which we never allow.
function sent_json(): bool
{
    return strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0])) === 'application/json';
}

// Whether a page of another site had the browser send this form. Browsers say so
// themselves, the older ones only by naming that site.
function posted_from_elsewhere(): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return false;
    }
    if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
        return in_array($_SERVER['HTTP_SEC_FETCH_SITE'], ['cross-site', 'same-site'], true);
    }
    $from = parse_url((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), PHP_URL_HOST);
    return is_string($from) && strcasecmp($from, (string) parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) !== 0;
}

// Whether a proxy in front of us may be believed. Off by default: X-Forwarded-*
// is written by whoever sends the request, so believing it unconditionally lets
// any reader dictate both what the log says about them and whether their
// session cookie is treated as secure.
function trust_proxy(): bool
{
    return config()['trust_proxy'] === true;
}

// Pure, and deliberately so — the same reason negotiate_locale() is: it is the
// only way to test every combination without standing up a proxy.
function pick_client_ip(?string $remote, ?string $forwarded, bool $trusted): ?string
{
    if ($trusted && $forwarded !== null) {
        // The last entry is the only one our own proxy wrote: a proxy appends
        // the address it saw to whatever header it received, so everything to
        // the left is what the client claimed. An entry that is not an address
        // is discarded rather than recorded.
        $hops = explode(',', $forwarded);
        // Some proxies write the port too: 192.0.2.1:51234, [2001:db8::1]:51234.
        $last = preg_replace('/^(?|\[([^\]]+)\](?::\d+)?|([\d.]+):\d+)$/D', '$1', trim(end($hops)));
        if (filter_var($last, FILTER_VALIDATE_IP) !== false) {
            return $last;
        }
    }
    return ($remote === null || $remote === '') ? null : $remote;
}

// The reader's address, as the server saw it — or as a trusted proxy reports it.
function client_ip(): ?string
{
    return pick_client_ip($_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null, trust_proxy());
}

// "on", "1" and any non-empty value other than "off" mean HTTPS: the variable
// is set by the web server and its spelling varies between them.
function pick_https(?string $https, ?string $forwardedProto, bool $trusted): bool
{
    if ($https !== null && $https !== '' && strtolower($https) !== 'off') {
        return true;
    }
    return $trusted && strtolower(trim((string) $forwardedProto)) === 'https';
}

// Whether this request reached us over HTTPS. Behind a proxy terminating TLS,
// PHP sees plain HTTP and only the proxy knows better, which is what
// trust_proxy is for: without it the session cookie loses its Secure flag on
// exactly the deployment the README recommends.
function request_is_https(): bool
{
    return pick_https($_SERVER['HTTPS'] ?? null, $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null, trust_proxy());
}

// The machine itself, the one place where browsers encrypt over plain HTTP.
function is_loopback(string $host): bool
{
    return preg_match('/^(localhost|127\.\d+\.\d+\.\d+|\[::1\])(:\d+)?$/D', $host) === 1;
}

// Named after the session's, which the browser only sends back over HTTPS.
function https_cookie(): string
{
    return config()['session_name'] . '_https';
}

// Whether the browser shows that it is on HTTPS, whatever reached us: it keeps
// that cookie, and sends it, nowhere else. A proxy that says nothing of HTTPS
// makes the two disagree.
function browser_on_https(): bool
{
    return field($_COOKIE, https_cookie()) !== '';
}

// Remembers that this instance answers over HTTPS, or that its proxy does not say
// so. Only for an administrator's own request: behind a proxy that passes the
// header on, anybody can write it, and every visitor would pay for one of them.
function note_https(): void
{
    $https = request_is_https();
    if (!$https && !browser_on_https()) {
        return;
    }
    try {
        $seen = last_milestone('https') !== null;
        if ($https && !$seen) {
            milestone('https');
        } elseif (!$https && $seen) {
            db()->exec("DELETE FROM milestones WHERE name = 'https'");
        }
    } catch (PDOException $e) {
        error_log('StashBin: HTTPS was not noted: ' . $e->getMessage());
    }
}

// Sends plain HTTP to HTTPS, once this instance has been seen to answer there:
// before that, the redirect could lead nowhere, and the administration page,
// which says what is wrong, would be out of reach.
function require_https(): void
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    // Nobody administers an open instance. The web server's own word will do
    // there: no visitor can write it.
    if (!auth_enabled() && pick_https($_SERVER['HTTPS'] ?? null, null, false)) {
        note_https();
    }
    // Without a proxy being trusted, its word is still enough not to redirect:
    // the visitor is on HTTPS already, and would go round in circles.
    if (request_is_https() || is_loopback($host) || browser_on_https()
        || pick_https(null, $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null, true)) {
        return;
    }
    try {
        if (last_milestone('https') === null) {
            return;
        }
    } catch (PDOException) {
        // Whatever needs the database will say so better than this would.
        return;
    }
    // A program is told rather than redirected: its password has just travelled
    // in the clear, and following would hide it.
    if (basename((string) $_SERVER['SCRIPT_NAME']) === 'api.php') {
        json_error(403, 'https_required');
    }
    // Dropped by a browser that really is on plain HTTP. One that comes back with
    // it was on HTTPS all along, and is not sent round again.
    setcookie(https_cookie(), '1', ['secure' => true] + cookie_options());
    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . (is_string(public_url(config()))
        ? base_url() . basename((string) $_SERVER['SCRIPT_NAME']) . ($query === '' ? '' : "?$query")
        : 'https://' . preg_replace('/:\d+$/', '', $host) . $_SERVER['REQUEST_URI']), true, 302);
    exit;
}

// The "public_url" setting with its final slash, null when it is empty, or false
// when no link could start with it: over plain HTTP it could not be read.
function public_url(array $config): string|false|null
{
    $url = trim((string) ($config['public_url'] ?? ''));
    if ($url === '') {
        return null;
    }
    $sound = preg_match('#^(https?)://([\w.-]+|\[[\da-f:.]+\])(:\d+)?(/[\w.~%/-]*)?$#Di', $url, $m) === 1
        && (strtolower($m[1]) === 'https' || is_loopback($m[2]));
    return $sound ? rtrim($url, '/') . '/' : false;
}

// The address of this directory as the visitor uses it, with its final slash.
// Always HTTPS, even when a proxy does not tell us: a link over plain HTTP
// could not be read, and would expose the key.
function base_url(): string
{
    $set = public_url(config());
    if (is_string($set)) {
        return $set;
    }
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    return (request_is_https() || !is_loopback($host) ? 'https' : 'http') . '://' . $host
        . rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
}

// The browser the reader declares. Kept because it is often the explanation for
// a burn-after-reading secret consumed before its recipient got to it: a chat
// application preloading the link.
function client_agent(): ?string
{
    return clean_agent((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

// The header holds whatever bytes the reader sent. MariaDB and PostgreSQL refuse
// the ones that are not UTF-8, and a refusal here comes after a single-use secret
// has been claimed: it would be lost to a log entry. No mb_* function either —
// mbstring is an extension a host may lack, and that cost just as much.
function clean_agent(string $agent): ?string
{
    if (!preg_match('//u', $agent)) {
        $agent = (string) preg_replace('/[^\x20-\x7E]/', '?', $agent);
    }
    preg_match('/^.{0,200}/us', trim($agent), $m);
    return $m[0] === '' ? null : $m[0];
}

// "8M" as a number of bytes; 0 means no limit, as it does to PHP.
function ini_bytes(string $value): int
{
    $unit = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3][strtolower(substr(trim($value), -1))] ?? 1;
    return (int) $value * $unit;
}

// How large a request may be: the setting, or what PHP itself accepts when that is
// less, so that a page never offers what would then be refused.
function max_size(): int
{
    $post = ini_bytes((string) ini_get('post_max_size'));
    $set = ini_bytes((string) config()['max_size']);
    return $post > 0 ? min($set, $post) : $set;
}
