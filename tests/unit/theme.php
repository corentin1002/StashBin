<?php
// src/theme.php
declare(strict_types=1);

group('Theme — light, dark, or as the system says');

test('each theme shows its own colours, and the automatic one leaves it to the system', function () {
    assert_contains('media="screen and (prefers-color-scheme: dark)"', scheme_media('dark', 'auto'), 'the system decides');
    assert_contains('media="screen"', scheme_media('dark', 'dark'), 'dark, always');
    assert_contains('media="not all"', scheme_media('dark', 'light'), 'dark, never');
    assert_contains('media="not all"', scheme_media('light', 'dark'), 'and the other way round');
});

test('every colour has a dark value', function () {
    $colours = static function (string $file): array {
        preg_match_all('/^\s*(--[\w-]+): #/m', (string) file_get_contents(ROOT . "/public/assets/$file"), $m);
        sort($m[1]);
        return $m[1];
    };
    assert_true($colours('dark.css') !== [], 'colours were found');
    assert_eq($colours('style.css'), $colours('dark.css'), 'the same names in both files');
});
