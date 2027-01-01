<?php
// Common ground for the test files: assertions, reporting, HTTP client.
//
// Every test file calls group() then test(), and ends with summary() whose
// return value becomes the process's exit code. No external dependency:
// neither Composer nor PHPUnit.
declare(strict_types=1);

final class Report
{
    public static int $passed = 0;
    /** @var list<array{string,string,string}> */
    public static array $failures = [];
    public static string $group = '';
    public static bool $color = true;
    public static bool $finished = false;
}

// The project's own directory, whichever file of a suite asks for it.
define('ROOT', dirname(__DIR__));

function c(string $code, string $text): string
{
    return Report::$color ? "\033[{$code}m{$text}\033[0m" : $text;
}

function group(string $title): void
{
    Report::$group = $title;
    fwrite(STDOUT, "\n  " . c('1', $title) . "\n");
}

// The files of a suite, in the order they run. Every file of the directory has to
// be named: one left out would be tests that silently never run.
//
// STASHBIN_ONLY, from "run.sh --only", keeps the ones it names.
//
// @return list<string> full paths
function parts(string $directory, array $names): array
{
    $found = array_map(static fn (string $file): string => basename($file, '.php'), glob(__DIR__ . "/$directory/*.php"));
    $mismatch = array_merge(array_diff($found, $names), array_diff($names, $found));
    if ($mismatch !== []) {
        throw new LogicException("tests/$directory/ and the list of its suite disagree about: " . implode(', ', $mismatch));
    }
    $only = array_filter(explode(',', (string) getenv('STASHBIN_ONLY')));
    $unknown = array_diff($only, $names);
    if ($unknown !== []) {
        throw new LogicException("No such part in tests/$directory/: " . implode(', ', $unknown));
    }
    return array_map(
        static fn (string $name): string => __DIR__ . "/$directory/$name.php",
        array_values($only === [] ? $names : array_intersect($names, $only))
    );
}

// A file that stops the program half way, with exit() for instance, would leave
// with a success.
register_shutdown_function(static function (): void {
    if (!Report::$finished) {
        fwrite(STDERR, "\n  The suite stopped before its end.\n");
        exit(1);
    }
});

function test(string $name, callable $fn): void
{
    try {
        $fn();
        Report::$passed++;
        fwrite(STDOUT, '    ' . c('32', '✔') . " $name\n");
    } catch (Throwable $e) {
        Report::$failures[] = [Report::$group, $name, $e->getMessage()];
        fwrite(STDOUT, '    ' . c('31', '✘') . " $name\n");
        foreach (explode("\n", $e->getMessage()) as $line) {
            fwrite(STDOUT, '        ' . c('31', $line) . "\n");
        }
    }
}

final class AssertionFailed extends RuntimeException {}

function render(mixed $v): string
{
    if (is_string($v)) {
        $s = strlen($v) > 200 ? substr($v, 0, 200) . '…' : $v;
        return '"' . str_replace("\n", '\n', $s) . '"';
    }
    return var_export($v, true);
}

function assert_true(bool $cond, string $what): void
{
    if (!$cond) {
        throw new AssertionFailed($what);
    }
}

function assert_eq(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(
            "$what\nexpected: " . render($expected) . "\ngot     : " . render($actual)
        );
    }
}

function assert_contains(string $needle, string $haystack, string $what): void
{
    if (!str_contains($haystack, $needle)) {
        throw new AssertionFailed(
            "$what\nlooked for: " . render($needle) . "\nin        : " . render($haystack)
        );
    }
}

function assert_not_contains(string $needle, string $haystack, string $what): void
{
    if (str_contains($haystack, $needle)) {
        throw new AssertionFailed(
            "$what\nshould not have contained: " . render($needle) . "\nin: " . render($haystack)
        );
    }
}

function assert_matches(string $pattern, string $subject, string $what): void
{
    if (!preg_match($pattern, $subject)) {
        throw new AssertionFailed(
            "$what\npattern: $pattern\nsubject: " . render($subject)
        );
    }
}

function assert_throws(callable $fn, string $what): void
{
    try {
        $fn();
    } catch (Throwable) {
        return;
    }
    throw new AssertionFailed("$what (no exception thrown)");
}

function summary(string $suite): int
{
    Report::$finished = true;
    $failed = count(Report::$failures);
    $total = Report::$passed + $failed;
    fwrite(STDOUT, "\n");
    if ($failed === 0) {
        fwrite(STDOUT, '  ' . c('32', "$suite: $total tests, all passed") . "\n");
        return 0;
    }
    fwrite(STDOUT, '  ' . c('31', "$suite: $total tests, $failed failed") . "\n");
    foreach (Report::$failures as [$g, $n, $m]) {
        fwrite(STDOUT, '    - ' . ($g !== '' ? "$g / " : '') . "$n\n");
    }
    return 1;
}

// Runs one of the bin/ scripts as an operator would, against the same database
// as the instance under test.
//
// @return array{int,string} exit code, and everything it printed
function run_cli(string $script, array $arguments = [], string $stdin = '', array $env = []): array
{
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . "/bin/$script", ...$arguments],
        [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
        $pipes,
        null,
        $env + getenv()
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    return [proc_close($process), $output];
}

// A second instance over the same database, with other environment variables: the
// settings are read at startup. A null value removes the variable.
// What it writes in its log goes to $log.
function with_instance(array $env, callable $use, string $log = '/dev/null', string $root = ROOT): void
{
    $port = 8099;
    $silent = ['file', $log, 'w'];
    $server = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public"],
        [1 => $silent, 2 => $silent],
        $pipes,
        null,
        array_filter($env + getenv(), static fn (?string $value): bool => $value !== null)
    );
    try {
        for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
            usleep(20_000);
        }
        assert_true($up !== false, 'the second instance answers');
        fclose($up);
        $use("http://127.0.0.1:$port");
    } finally {
        proc_terminate($server);
        proc_close($server);
        // What it could not reach is not out of reach for the instance under test.
        db()->exec("DELETE FROM milestones WHERE name IN ('directory_down', 'sso_down')");
    }
}

// The same with a line an administrator would change in config.php, for what no
// environment variable sets.
function with_config(string $line, string $changed, callable $use): void
{
    $root = sys_get_temp_dir() . '/stashbin-config-' . getmypid();
    mkdir($root);
    try {
        exec('cp -r ' . implode(' ', array_map(static fn (string $part): string => escapeshellarg(ROOT . "/$part"), ['src', 'public', 'config.php'])) . ' ' . escapeshellarg($root));
        $config = (string) file_get_contents("$root/config.php");
        assert_eq(1, substr_count($config, $line), 'the line is in config.php');
        file_put_contents("$root/config.php", str_replace($line, $changed, $config));
        with_instance([], $use, root: $root);
    } finally {
        exec('rm -r ' . escapeshellarg($root));
    }
}

// Runs the same piece of code in several processes at the same moment, and
// returns what each printed. $arguments has one list per process.
function at_once(string $code, array $arguments): array
{
    $start = (string) (microtime(true) + 0.2);
    $wait = 'require $argv[1]; db(); usleep(max(0, (int) (((float) $argv[2] - microtime(true)) * 1e6)));';
    $running = [];
    foreach ($arguments as $own) {
        $process = proc_open(
            [PHP_BINARY, '-r', $wait . $code, '--', ROOT . '/src/bootstrap.php', $start, ...array_map('strval', $own)],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        $running[] = [$process, $pipes[1]];
    }
    return array_map(static function (array $one): string {
        $printed = (string) stream_get_contents($one[1]);
        assert_eq(0, proc_close($one[0]), "no process crashes: $printed");
        return $printed;
    }, $running);
}

// The columns of a table, whichever engine holds it. Every engine has its own
// catalogue — PRAGMA here, information_schema there — but they all describe the
// result of a query, and a query returning no rows still describes its columns.
//
// @return list<string>
function table_columns(PDO $pdo, string $table): array
{
    $stmt = $pdo->query("SELECT * FROM $table LIMIT 0");
    $columns = [];
    for ($i = 0; $i < $stmt->columnCount(); $i++) {
        $columns[] = $stmt->getColumnMeta($i)['name'];
    }
    return $columns;
}

// ---------------------------------------------------------------------------
// Minimal HTTP client, with session cookie handling.
// ---------------------------------------------------------------------------

final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {}

    public function json(): mixed
    {
        return json_decode($this->body, true);
    }

    /** Returns the header's first value (case-insensitive comparison). */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /** @return list<string> every value of the header */
    public function headerAll(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }
}

// What a browser could have encrypted, as far as the server can tell.
function sealed_payload(array $change = []): array
{
    return array_replace(['v' => 1, 'iv' => str_repeat('A', 16), 'salt' => str_repeat('B', 22), 'iter' => 310000, 'pwd' => 0, 'ct' => str_repeat('C', 28)], $change);
}

final class Http
{
    private string $jar;

    // The language is set explicitly rather than left to the server's fallback:
    // the tests assert French labels, while the fallback serves English.
    // Passing null sends no header at all — that is how the fallback itself
    // gets tested.
    public function __construct(private string $base, private ?string $language = 'fr')
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'stashbin-cookies-');
    }

    /** Starts again from a blank session (useful for testing anonymous access). */
    public function forgetCookies(): void
    {
        file_put_contents($this->jar, '');
    }

    /** The cookies kept so far, each as "name=value". @return list<string> */
    public function cookies(): array
    {
        $kept = array_map(static fn (string $line): array => explode("\t", $line), file($this->jar, FILE_IGNORE_NEW_LINES) ?: []);
        return array_values(array_map(
            static fn (array $cookie): string => "$cookie[5]=$cookie[6]",
            array_filter($kept, static fn (array $cookie): bool => count($cookie) === 7)
        ));
    }

    /** Another client with the same cookies, except the session's: this browser
     *  after PHP has forgotten its session, or a thief's with a copy of them. */
    public function withoutSession(): self
    {
        $copy = new self($this->base, $this->language);
        file_put_contents($copy->jar, implode('', array_filter(
            file($this->jar),
            static fn (string $line): bool => (explode("\t", $line)[5] ?? '') !== 'stashbin'
        )));
        return $copy;
    }

    public function get(string $path, bool $follow = false): Response
    {
        return $this->request('GET', $path, null, [], $follow);
    }

    /** @param array<string,string>|string $body */
    public function post(string $path, array|string $body, array $headers = []): Response
    {
        return $this->request('POST', $path, $body, $headers, false);
    }

    public function request(
        string $method,
        string $path,
        array|string|null $body = null,
        array $headers = [],
        bool $follow = false,
        bool $rawPath = false,
    ): Response {
        $url = $this->base . $path;
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_TIMEOUT => 30,
            // Lets the server see ".." as-is; otherwise curl resolves it
            // itself and the climb-out attempt is never transmitted.
            CURLOPT_PATH_AS_IS => $rawPath,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }
        if ($this->language !== null && !isset($headers['Accept-Language'])) {
            $headers['Accept-Language'] = $this->language;
        }
        if ($headers !== []) {
            $flat = [];
            foreach ($headers as $k => $v) {
                $flat[] = "$k: $v";
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $flat);
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            throw new RuntimeException('HTTP request failed: ' . curl_error($ch) . " ($method $url)");
        }
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        $headers = [];
        foreach (explode("\r\n", substr($raw, 0, $headerSize)) as $line) {
            if (!str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))][] = trim($v);
        }

        return new Response($status, $headers, substr($raw, $headerSize));
    }

    /**
     * Fires the same GET several times at once, and returns every status and
     * body. Bodies matter: a crash came back as 200 with a stack trace in it,
     * so counting statuses alone would call a failure a success.
     *
     * @return list<array{status:int,body:string}>
     */
    public function parallelGet(string $path, int $times, ?callable $headers = null): array
    {
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < $times; $i++) {
            $ch = curl_init($this->base . $path);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers === null ? [] : $headers($i)]);
            curl_multi_add_handle($multi, $ch);
            $handles[] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi);
            }
        } while ($running && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $ch) {
            $out[] = [
                'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => (string) curl_multi_getcontent($ch),
            ];
            curl_multi_remove_handle($multi, $ch);
        }
        curl_multi_close($multi);

        return $out;
    }

    /**
     * Sends wrong passwords all at once, each from a session of its own: PHP
     * locks a session for the length of a request, which would queue them.
     *
     * @return list<int> the statuses
     */
    public static function parallelLogins(string $base, int $times): array
    {
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < $times; $i++) {
            $ch = curl_init("$base/login.php");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 30]);
            preg_match('/name="csrf" value="([^"]+)"/', (string) curl_exec($ch), $m);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                'csrf' => $m[1] ?? '', 'username' => "parallel-$i", 'password' => 'wrong',
            ]));
            curl_multi_add_handle($multi, $ch);
            $handles[] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi);
            }
        } while ($running && $status === CURLM_OK);

        $statuses = [];
        foreach ($handles as $ch) {
            $statuses[] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_multi_remove_handle($multi, $ch);
        }
        curl_multi_close($multi);
        return $statuses;
    }

    /** Opens a session for this account. Returns the CSRF token of the creation page. */
    public function login(string $user, string $password): string
    {
        $page = $this->get('/login.php')->body;
        if (!preg_match('/name="csrf" value="([^"]+)"/', $page, $m)) {
            throw new RuntimeException('no CSRF token found on login.php');
        }
        $res = $this->post('/login.php', ['csrf' => $m[1], 'username' => $user, 'password' => $password]);
        if ($res->status !== 302) {
            throw new RuntimeException("sign-in refused for \"$user\" (HTTP {$res->status})");
        }
        return $this->csrfToken();
    }

    /** Presses the button of the deletion page, as its script would. */
    public function deleteByToken(string $id, string $deleteToken, ?string $csrf = null): Response
    {
        if ($csrf === null) {
            preg_match('/name="csrf" value="([^"]+)"/', $this->get('/delete.php?id=' . $id)->body, $m);
            $csrf = $m[1] ?? '';
        }
        return $this->post('/delete.php', ['csrf' => $csrf, 'id' => $id, 'token' => $deleteToken]);
    }

    /** One sign-in attempt, whatever comes of it. Keep $csrf to reuse a form. */
    public function attemptLogin(string $user, string $password, ?string $csrf = null): Response
    {
        if ($csrf === null) {
            preg_match('/name="csrf" value="([^"]+)"/', $this->get('/login.php')->body, $m);
            $csrf = $m[1] ?? '';
        }
        return $this->post('/login.php', ['csrf' => $csrf, 'username' => $user, 'password' => $password]);
    }

    /** Submits a form of this page, with the CSRF token it carries. */
    public function submit(string $page, array $fields): Response
    {
        preg_match('/name="csrf" value="([^"]+)"/', $this->get($page)->body, $m);
        return $this->post($page, ['csrf' => $m[1] ?? ''] + $fields);
    }

    /** CSRF token published by index.php for the JavaScript. */
    public function csrfToken(): string
    {
        $page = $this->get('/index.php')->body;
        if (!preg_match('/csrf-token" content="([^"]+)"/', $page, $m)) {
            throw new RuntimeException('no CSRF token found on index.php');
        }
        return $m[1];
    }

    /** Creates a secret and returns the decoded JSON response. */
    public function createSecret(array $overrides = [], ?string $token = null): Response
    {
        $payload = ($overrides['payload'] ?? null) === null
            ? sealed_payload()
            : $overrides['payload'];

        $body = ['payload' => $payload];
        foreach (['expire', 'burn', 'max_reads', 'idempotency_key', 'link_proof'] as $k) {
            if (array_key_exists($k, $overrides)) {
                $body[$k] = $overrides[$k];
            }
        }
        if (array_key_exists('raw', $overrides)) {
            $body = $overrides['raw'];
        }

        return $this->post('/api.php', is_string($body) ? $body : json_encode($body), [
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $token ?? $this->csrfToken(),
        ]);
    }
}
