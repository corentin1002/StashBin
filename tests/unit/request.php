<?php
// src/request.php
declare(strict_types=1);

group('Behind a proxy — pick_client_ip() / pick_https()');

// Pure functions, and deliberately so: X-Forwarded-* is written by whoever
// sends the request, and every combination of trusted and forged has to be
// checked without standing up a proxy to do it.

test('an untrusted X-Forwarded-For is ignored, whatever it claims', function () {
    // Believing it would let a reader choose what the access log says about
    // them — the whole point of the log being to say who came.
    assert_eq('192.0.2.7', pick_client_ip('192.0.2.7', '203.0.113.9', false), 'the address the server saw');
    assert_eq('192.0.2.7', pick_client_ip('192.0.2.7', '203.0.113.9, 198.51.100.1', false), 'a chain changes nothing');
});

test('a trusted proxy names the reader, not itself', function () {
    // Without this, every access behind a TLS terminator is logged as coming
    // from the proxy, and the log says nothing at all.
    assert_eq('203.0.113.9', pick_client_ip('10.0.0.2', '203.0.113.9', true), 'the client the proxy saw');
    assert_eq('2001:db8::9', pick_client_ip('10.0.0.2', '2001:db8::9', true), 'over IPv6 as well');
    foreach (['203.0.113.9:51234' => '203.0.113.9', '[2001:db8::9]:51234' => '2001:db8::9', '[2001:db8::9]' => '2001:db8::9'] as $written => $address) {
        assert_eq($address, pick_client_ip('10.0.0.2', $written, true), "written $written");
    }
});

test('a reader cannot slip an address in ahead of the one the proxy saw', function () {
    // nginx's usual $proxy_add_x_forwarded_for appends: a client sending the
    // header itself ends up on the left, and its real address on the right.
    assert_eq('203.0.113.9', pick_client_ip('10.0.0.2', '1.2.3.4, 203.0.113.9', true), 'the forged entry is ignored');
    assert_eq('203.0.113.9', pick_client_ip('10.0.0.2', ' 1.2.3.4 ,5.6.7.8,  203.0.113.9 ', true), 'however many there are');
    assert_eq('10.0.0.2', pick_client_ip('10.0.0.2', '1.2.3.4, junk', true), 'never falls back to a claimed one');
});

test('a forged X-Forwarded-For falls back rather than being recorded', function () {
    foreach (['pas-une-adresse', '', '<script>', '999.999.999.999'] as $forged) {
        assert_eq('10.0.0.2', pick_client_ip('10.0.0.2', $forged, true), "rejected: \"$forged\"");
    }
});

test('no address at all is null, never an empty string', function () {
    assert_eq(null, pick_client_ip(null, null, false), 'nothing to record');
    assert_eq(null, pick_client_ip('', null, true), 'an empty REMOTE_ADDR is not an address');
});

test('HTTPS is recognised however the web server spells it', function () {
    assert_true(pick_https('on', null, false), '"on"');
    assert_true(pick_https('1', null, false), '"1"');
    assert_true(!pick_https('off', null, false), '"off" means plain HTTP');
    assert_true(!pick_https(null, null, false), 'absent means plain HTTP');
});

test('X-Forwarded-Proto counts only from a trusted proxy', function () {
    // This is what marks the session cookie Secure. Believed unconditionally,
    // any client could claim its own connection was encrypted.
    assert_true(!pick_https(null, 'https', false), 'ignored when no proxy is declared');
    assert_true(pick_https(null, 'https', true), 'honoured when one is');
    assert_true(pick_https(null, ' HTTPS ', true), 'case and spacing forgiven');
    assert_true(!pick_https(null, 'http', true), 'and it has to actually say https');
});

// ---------------------------------------------------------------------------
group('The address of the site — public_url()');

test('is read off each request unless it is set', function () {
    foreach ([[], ['public_url' => ''], ['public_url' => null]] as $config) {
        assert_eq(null, public_url($config), json_encode($config));
    }
    foreach (['https://example.org', 'https://example.org/', ' https://example.org:8443/a/b/ ', 'https://[2001:db8::1]/x', 'http://localhost:8080/'] as $url) {
        assert_eq(rtrim(trim($url), '/') . '/', public_url(['public_url' => $url]), $url);
    }
});

test('is not taken when a link could not start with it', function () {
    foreach (['example.org', 'http://example.org/', 'https://', 'ftp://example.org', 'https://example.org/?a=b', 'https://example.org/#x', "https://example.org/\nX: y", 'https://a@example.org/'] as $url) {
        assert_eq(false, public_url(['public_url' => $url]), $url);
    }
});

// ---------------------------------------------------------------------------
group('The browser a reader declares — clean_agent()');

test('is kept to 200 characters, never cut in the middle of one', function () {
    assert_eq('Mozilla/5.0', clean_agent('  Mozilla/5.0 '), 'an ordinary one is kept as it is');
    assert_eq(str_repeat('é', 200), clean_agent(str_repeat('é', 300)), 'characters, not bytes');
    assert_eq(null, clean_agent('   '), 'nothing declared, nothing recorded');
});

test('is always text the database accepts', function () {
    assert_eq('Bad??Agent', clean_agent("Bad\xff\xfeAgent"), 'stray bytes replaced');
});

test('needs no extension the README does not ask for', function () {
    // mbstring is absent from some hosts, and its absence only showed once a
    // real browser opened a secret.
    foreach (['src/*.php', 'src/*/*.php', 'public/*.php', 'bin/*.php'] as $pattern) {
        foreach (glob(ROOT . "/$pattern") as $file) {
            assert_true(!preg_match('/\bmb_\w+\(/', file_get_contents($file)), basename($file) . ' calls no mb_* function');
        }
    }
});
