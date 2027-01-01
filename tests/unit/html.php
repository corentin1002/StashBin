<?php
// src/html.php
declare(strict_types=1);

group('HTML escaping — e()');

test('escapes angle brackets and the ampersand', function () {
    assert_eq('&lt;script&gt;alert(1)&lt;/script&gt;', e('<script>alert(1)</script>'), 'tag neutralised');
    assert_eq('a &amp;&amp; b', e('a && b'), 'ampersand escaped');
});

test('escapes single and double quotes', function () {
    // ENT_QUOTES: without it, an attribute value would be injectable.
    assert_eq('&quot;', e('"'), 'double quote');
    assert_eq('&#039;', e("'"), 'apostrophe');
});

test('preserves valid UTF-8', function () {
    assert_eq('éàü — 🔐', e('éàü — 🔐'), 'accents and emoji intact');
});

test('returns an empty string on invalid UTF-8 (no ENT_SUBSTITUTE)', function () {
    // Current behaviour, documented: htmlspecialchars() is called without
    // ENT_SUBSTITUTE, so an invalid sequence empties the output instead of
    // being replaced by U+FFFD.
    assert_eq('', e("\xC3\x28"), 'invalid UTF-8 sequence');
});

test('lets text without special characters through', function () {
    assert_eq('alice', e('alice'), 'neutral text unchanged');
});

// ---------------------------------------------------------------------------
group('Dates — utc_stamp()');

test('renders a date in UTC, whatever the server thinks its timezone is', function () {
    // The server cannot know where the reader is, so what it writes is UTC and
    // says so: the browser is what turns it into local time afterwards.
    $previous = date_default_timezone_get();
    date_default_timezone_set('Pacific/Kiritimati');
    $rendered = utc_stamp(1_700_000_000);
    date_default_timezone_set($previous);
    assert_eq('2023-11-14 22:13 UTC', $rendered, 'UTC, minute precision, named');
});

test('time_tag() carries the instant for the script and a date for everyone else', function () {
    // Two renderings of one instant: the attribute the browser rewrites from,
    // and the text a reader sees when no script runs.
    $html = time_tag(1_700_000_000);
    assert_contains('datetime="2023-11-14T22:13:20+00:00"', $html, 'machine-readable instant');
    assert_contains('data-stamp="1700000000"', $html, 'seconds for the script');
    assert_contains('>2023-11-14 22:13 UTC<', $html, 'and a readable fallback');
});

test('time_tag() renders a missing date as a dash, not as an empty element', function () {
    assert_eq(e(t('secrets.unknown')), time_tag(null), 'nothing to convert, nothing to mark up');
});

test('renders a missing date as a dash rather than as 1970', function () {
    assert_eq(t('secrets.unknown'), utc_stamp(null), 'no date invented');
});

test('a page names its script and styles by an address that follows them', function () {
    $page = page_start('about.page_title') . page_end('view');
    preg_match_all('/(?:src|href)="(assets\/[^"?]+\.(?:js|css))(\?v=[0-9a-f]+)?"/', $page, $m, PREG_SET_ORDER);
    assert_eq(4, count($m), 'three stylesheets and a script');
    foreach ($m as [, $file, $version]) {
        assert_eq('?v=' . dechex(filemtime(ROOT . "/public/$file")), $version, $file);
    }
});

group('Access log — browser_name()');

test('a browser is named as people know it', function () {
    $chrome = 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';
    foreach ([
        'Chrome, Linux' => "Mozilla/5.0 (X11; Linux x86_64) $chrome",
        'Edge, Windows' => "Mozilla/5.0 (Windows NT 10.0; Win64; x64) $chrome Edg/140.0.0.0",
        'Firefox, Windows' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:142.0) Gecko/20100101 Firefox/142.0',
        'Safari, macOS' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Safari/605.1.15',
        'Safari, iPhone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Mobile/15E148 Safari/604.1',
        'Chrome, iPhone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0 Mobile/15E148 Safari/604.1',
        'Samsung Internet, Android' => 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/28.0 Chrome/130.0.0.0 Mobile Safari/537.36',
    ] as $name => $agent) {
        assert_eq($name, browser_name($agent), $agent);
    }
});

test('a program keeps its own words, above all when it passes for a browser', function () {
    foreach ([null, '', 'curl/8.21.0', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15) AppleWebKit/537.36 (KHTML, like Gecko; compatible; Slackbot 1.0) Chrome/100.0 Safari/537.36', 'Chrome/140.0'] as $agent) {
        assert_eq(null, browser_name($agent), var_export($agent, true));
    }
});
