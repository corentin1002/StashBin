<?php
// src/session.php
declare(strict_types=1);

group('CSRF tokens — csrf_token() / check_csrf()');

test('produces a 256-bit token in hexadecimal', function () {
    $t = csrf_token();
    assert_matches('/^[0-9a-f]{64}$/', $t, '64-character hexadecimal token');
});

test('stays stable for the duration of the session', function () {
    assert_eq(csrf_token(), csrf_token(), 'token constant within one session');
});

test('accepts the current token', function () {
    assert_true(check_csrf(csrf_token()), 'valid token accepted');
});

test('refuses a wrong, empty or truncated token', function () {
    assert_true(!check_csrf('mauvais'), 'arbitrary token refused');
    assert_true(!check_csrf(''), 'empty token refused');
    assert_true(!check_csrf(substr(csrf_token(), 0, 63)), 'truncated token refused');
});

test('refuses a token differing by a single character', function () {
    $t = csrf_token();
    $altered = $t[0] === 'a' ? 'b' . substr($t, 1) : 'a' . substr($t, 1);
    assert_true(!check_csrf($altered), 'strict comparison');
});
