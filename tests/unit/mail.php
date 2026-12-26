<?php
// src/mail.php
declare(strict_types=1);

group('Emails');

$link = 'https://stash.example/invite.php#abc-DEF_123';
$guest = ['username' => 'zoé', 'pending' => true, 'expires' => 1_000_000 + 72 * 3600];

test('no email is sent until a valid sender is configured', function () {
    foreach ([[], ['mail_from' => ''], ['mail_from' => 'nobody'], ['mail_from' => "a@example.org\r\nBcc: b@example.org"]] as $config) {
        assert_eq(null, mail_sender($config), json_encode($config));
    }
    assert_eq('a@example.org', mail_sender(['mail_from' => ' a@example.org ']), 'once it is');
});

test('a host that disables mail() is a refusal, not a crash', function () {
    $code = 'require $argv[1]; var_dump(send_mail("a@example.org", "b@example.org", ["subject" => "s", "text" => "t", "html" => "h"]));';
    $process = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=mail', '-r', $code, '--', ROOT . '/src/bootstrap.php'],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    assert_eq('bool(false)', trim((string) stream_get_contents($pipes[1])), 'refused');
    assert_eq(0, proc_close($process), 'and the page goes on to show the link');
});

test('one address is accepted, never a list or a smuggled header', function () {
    assert_true(valid_email('someone+tag@example.org'), 'an ordinary one');
    foreach (['', 'a@example.org, b@example.org', '"a, b"@example.org', "a@example.org\r\nBcc: b@example.org"] as $bad) {
        assert_true(!valid_email($bad), json_encode($bad));
    }
});

test('the message says who it is for, how long the link lasts, and carries it whole', function () use ($guest, $link) {
    $message = invitation_message($guest, $link, 'fr', 1_000_000);
    foreach (['text', 'html'] as $part) {
        assert_contains($link, $message[$part], "$part: the link");
        assert_contains('zoé', $message[$part], "$part: the name to sign in with");
        assert_contains('expire dans 72 h', $message[$part], "$part: its lifetime");
    }
    $late = invitation_message($guest, $link, 'fr', $guest['expires'] - 60);
    assert_contains('expire dans 1 h', $late['text'], 'what is left of it, not what it started with');
});

test('the message is written in the language asked for, and differs for a reset', function () use ($guest, $link) {
    $texts = [];
    foreach (available_locales() as $locale) {
        foreach ([true, false] as $pending) {
            $message = invitation_message(['pending' => $pending] + $guest, $link, $locale, 1_000_000);
            assert_contains('<html lang="' . $locale . '">', $message['html'], $locale);
            assert_not_contains('mail.', $message['text'], "$locale: no key left untranslated");
            $texts[] = $message['subject'];
        }
    }
    assert_eq($texts, array_values(array_unique($texts)), 'four subjects, none alike');
});

test('an account name cannot put markup into the message', function () use ($guest, $link) {
    $html = invitation_message(['username' => '<img src=x>'] + $guest, $link, 'en', 1_000_000)['html'];
    assert_not_contains('<img', $html, 'escaped');
    assert_contains('&lt;img src=x&gt;', $html, 'and still shown');
});

test('the message loads nothing from outside', function () use ($guest, $link) {
    $html = invitation_message($guest, $link, 'en', 1_000_000)['html'];
    assert_eq(0, preg_match('/\ssrc=|url\(|<link|<script|<img/i', $html), 'opening it tells nobody');
});
