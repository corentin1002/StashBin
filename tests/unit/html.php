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
