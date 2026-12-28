<?php
// src/tokens.php
declare(strict_types=1);

group('API tokens — token_expiry() / valid_token_name()');

test('a token lasts until the end of the day chosen, in UTC', function () {
    $noon = gmmktime(12, 0, 0, 12, 31, 2026);
    assert_eq(null, token_expiry('', $noon), 'no day: no expiry');
    assert_eq(gmmktime(23, 59, 59, 12, 31, 2026), token_expiry('2026-12-31', $noon), 'today');
    foreach (['2026-12-30', '2027-02-31', '2027-1-1', '31/12/2027', '2027-01-01 10:00', 'never', '+1 year', "2027-01-01\0", "2027-01-01\n"] as $wrong) {
        assert_eq(false, token_expiry($wrong, $noon), $wrong);
    }
});

test('a token has a name that can be displayed', function () {
    assert_true(valid_token_name('Sauvegarde n° 1 : nuit'), 'ordinary');
    assert_true(valid_token_name(str_repeat('🔑', 100)), 'as long as the field allows');
    foreach (['', "two\nlines", "\xff", str_repeat('a', 101)] as $wrong) {
        assert_true(!valid_token_name($wrong), var_export($wrong, true));
    }
});
