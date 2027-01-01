<?php
// Methods, and the language of the answers.
declare(strict_types=1);

group('HTTP methods');

test('an identifier followed by a line break is malformed, wherever it leads', function () use ($http) {
    foreach (['', '&meta=1', '&delete=x'] as $rest) {
        assert_eq(400, $http->get("/api.php?id=abcdefghijkl%0a$rest")->status, "refused ($rest)");
    }
});


foreach (['PUT', 'DELETE', 'PATCH'] as $method) {
    test("the $method method is refused (405)", function () use ($http, $method) {
        $res = $http->request($method, '/api.php');
        assert_eq(405, $res->status, "$method not allowed");
    });
}

// ---------------------------------------------------------------------------
group('Language of the response');

test('an error carries a stable code and a translated message', function () use ($http) {
    $res = $http->request('GET', '/api.php?id=' . str_repeat('z', 16), null, ['Accept-Language' => 'en']);
    assert_eq(404, $res->status, 'nonexistent secret');
    assert_eq('not_found', $res->json()['code'], 'the code does not change with the language');
    assert_eq('not found', $res->json()['error'], 'the message, by contrast, is translated');
});

test('without a language header, the API answers in the fallback language', function () use ($base) {
    // A client silent about language: default_locale decides, and it is "en".
    $silent = new Http($base, language: null);
    $res = $silent->get('/api.php?id=' . str_repeat('z', 16));
    assert_eq('not found', $res->json()['error'], 'falls back to English');
});

test('the requested language alters neither the status nor the code', function () use ($http) {
    foreach (['fr', 'en', 'de', ''] as $lang) {
        $res = $http->request('GET', '/api.php?id=!!!', null, $lang === '' ? [] : ['Accept-Language' => $lang]);
        assert_eq(400, $res->status, "invalid identifier, whatever the language (\"$lang\")");
        assert_eq('invalid_id', $res->json()['code'], "code unchanged (\"$lang\")");
    }
});

test('every response announces that it depends on the requested language', function () use ($http) {
    $res = $http->get('/api.php?id=' . str_repeat('z', 16));
    assert_contains('Accept-Language', (string) $res->header('Vary'), 'Vary header set');
});

test('a language picked once is served from then on, in this browser alone', function () use ($base) {
    $served = static function (Http $browser, string $query = ''): string {
        preg_match('/<html lang="([^"]+)"/', $browser->get('/login.php' . $query)->body, $m);
        return $m[1] ?? '';
    };
    $browser = new Http($base);
    assert_eq('fr', $served($browser), 'its own language first');
    $browser->get('/login.php?lang=klingon');
    assert_eq('fr', $served($browser), 'a language that does not exist is not a choice');

    // PHP works it out from a date: a second less when the clock ticks in between.
    $cookie = implode("\n", preg_grep('/^stashbin_lang=/', $browser->get('/login.php?lang=de')->headerAll('Set-Cookie')));
    assert_matches('/^stashbin_lang=de;.*Max-Age=(31536000|31535999);/', $cookie, 'kept for a year');
    assert_contains('HttpOnly', $cookie, 'like the other cookies');
    assert_eq('de', $served($browser), 'the choice outranks the browser');
    assert_eq('nicht gefunden', $browser->get('/api.php?id=' . str_repeat('z', 16))->json()['error'], 'in the messages too');
    assert_eq('en', $served($browser, '?lang=en'), 'the address outranks it');
    assert_eq('en', $served($browser), 'and becomes the new choice');
    assert_eq('fr', $served(new Http($base)), 'another browser is left alone');

    $forged = (new Http($base))->request('GET', '/login.php', null, ['Cookie' => 'stashbin_lang=../../config']);
    assert_contains('<html lang="fr"', $forged->body, 'a cookie naming no language is ignored');
});

test('a theme picked once is served from then on, in this browser alone', function () use ($base) {
    $dark = static fn (Http $browser, string $page = '/login.php'): string
        => preg_match('/dark\.css[^"]*" data-scheme="dark" media="([^"]+)"/', $browser->get($page)->body, $m) ? $m[1] : '';
    $system = 'screen and (prefers-color-scheme: dark)';
    $browser = new Http($base);
    assert_eq($system, $dark($browser), 'the system decides first');
    assert_eq($system, $dark($browser, '/login.php?theme=pink'), 'a theme that does not exist is not a choice');

    $cookie = implode("\n", preg_grep('/^stashbin_theme=/', $browser->get('/login.php?theme=dark')->headerAll('Set-Cookie')));
    assert_matches('/^stashbin_theme=dark;.*Max-Age=(31536000|31535999);/', $cookie, 'kept for a year');
    assert_contains('HttpOnly', $cookie, 'like the other cookies');
    assert_eq('screen', $dark($browser), 'dark from then on');
    assert_eq('not all', $dark($browser, '/login.php?theme=light'), 'the address outranks it');
    assert_eq($system, $dark(new Http($base)), 'another browser is left alone');

    $forged = (new Http($base))->request('GET', '/login.php', null, ['Cookie' => 'stashbin_theme="><script>']);
    assert_not_contains('"><script>', $forged->body, 'a cookie naming no theme is ignored');
});
