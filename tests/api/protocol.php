<?php
// Methods, and the language of the answers.
declare(strict_types=1);

group('HTTP methods');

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
