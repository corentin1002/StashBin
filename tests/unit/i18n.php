<?php
// src/i18n.php and the dictionaries of src/lang/.
declare(strict_types=1);

group('Language — reading Accept-Language');

test('sorts tags by decreasing quality', function () {
    assert_eq(
        ['de', 'en', 'fr'],
        parse_accept_language('fr;q=0.3, en;q=0.7, de'),
        'quality outranks the order written'
    );
});

test('keeps the header order at equal quality', function () {
    assert_eq(['en', 'fr', 'de'], parse_accept_language('en, fr, de'), 'implicit preference respected');
});

test('accepts whitespace and any case', function () {
    assert_eq(['en-us', 'fr'], parse_accept_language('  EN-US , FR ; Q=0.5 '), 'normalised to lowercase');
});

test('discards a tag of zero quality', function () {
    assert_eq(['fr'], parse_accept_language('en;q=0, fr'), 'q=0 means "definitely not"');
});

test('ignores anything not shaped like a tag', function () {
    assert_eq(['fr'], parse_accept_language('*, <script>, 1;;;, fr'), 'unreadable entries discarded');
    assert_eq([], parse_accept_language(''), 'empty header');
});

// ---------------------------------------------------------------------------
group('Language — negotiation');

test('picks the first available language', function () {
    assert_eq('en', negotiate_locale('en;q=0.9, fr;q=0.2', null, ['en', 'fr'], 'fr'), 'English preferred');
    assert_eq('fr', negotiate_locale('fr, en', null, ['en', 'fr'], 'en'), 'French preferred');
});

test('reduces a regional tag to its language', function () {
    assert_eq('fr', negotiate_locale('fr-CA', null, ['en', 'fr'], 'en'), 'fr-CA served as fr');
    assert_eq('en', negotiate_locale('en-GB;q=0.9, de;q=0.8', null, ['en', 'fr'], 'fr'), 'en-GB served as en');
});

test('skips languages we cannot serve', function () {
    assert_eq('en', negotiate_locale('de, es, en', null, ['en', 'fr'], 'fr'), 'first known language kept');
});

test('falls back when nothing matches', function () {
    assert_eq('fr', negotiate_locale('de, es', null, ['en', 'fr'], 'fr'), 'falls back to the default language');
    assert_eq('fr', negotiate_locale(null, null, ['en', 'fr'], 'fr'), 'no header at all');
});

test('a language we cannot serve yields English', function () {
    // This is the shipped setting: default_locale is "en".
    assert_eq('en', fallback_locale(), 'fallback configured to English');
    assert_eq('en', negotiate_locale('tlh, xx', null, available_locales(), fallback_locale()), 'none of them matches');
    assert_eq('en', negotiate_locale(null, null, available_locales(), fallback_locale()), 'no header at all');
});

test('the reference language stays French, whatever the fallback serves', function () {
    // The two roles are distinct: "en" is served for want of better, "fr"
    // supplies the keys a partial translation lacks.
    assert_eq('fr', reference_locale(), 'fr remains the reference');
    assert_true(fallback_locale() !== reference_locale(), 'the two are no longer conflated');
});

test('a regional fallback is served in its language', function () {
    foreach (['en-US' => 'en', 'de_AT' => 'de', 'xx' => 'fr'] as $configured => $served) {
        $said = [];
        exec("STASHBIN_LOCALE=$configured " . PHP_BINARY . ' -r ' . escapeshellarg('require $argv[1]; echo fallback_locale();') . ' ' . ROOT . '/src/bootstrap.php', $said);
        assert_eq($served, $said[0] ?? '', $configured);
    }
});

test('the explicit parameter outranks the header', function () {
    assert_eq('en', negotiate_locale('fr', 'en', ['en', 'fr'], 'fr'), 'the visitor\'s choice takes priority');
});

test('an unknown explicit parameter does not derail negotiation', function () {
    assert_eq('en', negotiate_locale('en', 'klingon', ['en', 'fr'], 'fr'), 'we fall back to the header');
    assert_eq('fr', negotiate_locale('de', '../fr', ['en', 'fr'], 'fr'), 'no path ever becomes a language');
});

// ---------------------------------------------------------------------------
group('Language — dictionaries');

test('French and English are on offer', function () {
    assert_true(in_array('fr', available_locales(), true), 'fr present');
    assert_true(in_array('en', available_locales(), true), 'en present');
});

test('every language on offer translates all the reference keys', function () {
    // fr.php is the reference: a key missing from it would have no fallback.
    foreach (available_locales() as $locale) {
        $missing = array_diff(array_keys(load_lang(reference_locale())), array_keys(load_lang($locale)));
        assert_eq([], array_values($missing), "untranslated keys in \"$locale\": " . implode(', ', $missing));
    }
});

test('no translation leaves an orphan placeholder', function () {
    // A {placeholder} present on one side and absent on the other would show
    // stray text, or lose the data it was meant to carry.
    $fr = load_lang(reference_locale());
    foreach (available_locales() as $locale) {
        foreach (load_lang($locale) as $key => $text) {
            preg_match_all('/\{(\w+)\}/', $fr[$key] ?? '', $expected);
            preg_match_all('/\{(\w+)\}/', $text, $actual);
            sort($expected[1]);
            sort($actual[1]);
            assert_eq($expected[1], $actual[1], "placeholders of \"$key\" in \"$locale\"");
        }
    }
});

test('every language of src/lang/ is offered on the page, under its own name', function () {
    $files = array_map(static fn (string $f): string => basename($f, '.php'), glob(ROOT . '/src/lang/*.php'));
    $html = language_menu(['id' => 'a"b', 'lang' => 'fr']);
    foreach ($files as $locale) {
        assert_contains('href="?lang=' . $locale . '&amp;id=a%22b" lang="' . $locale . '"', $html, "$locale: this very page");
        assert_contains('>' . load_lang($locale)['language.name'] . '</a>', $html, "$locale: named");
    }
    assert_eq(count($files), substr_count($html, '<a '), 'and no other');
    assert_matches('/lang="' . locale() . '" aria-current="true"/', $html, 'the one in use is marked');
    assert_eq('xx', language_name('xx'), 'a file that does not name itself goes by its tag');
});

test('a language name that is a path reads no file', function () {
    // The name becomes a path, and "require" executes what it finds:
    // "../../config" points at the repository's config.php, which would then
    // be served as a dictionary. No caller can lead there today — locale()
    // only returns languages that are actually listed — but the function does
    // not rely on its sole caller to stay safe.
    assert_eq([], load_lang('../../config'), 'climbing up to the configuration refused');
    assert_eq([], load_lang('fr/../../../config'), 'traversal refused');
    assert_eq([], load_lang('inexistante'), 'unknown language: empty dictionary');
});

// ---------------------------------------------------------------------------
group('Language — translation');

test('returns the string for the key asked for', function () {
    // Outside an HTTP request no language is requested: the fallback serves.
    assert_eq('not found', t('error.not_found'), 'key translated in the fallback language');
});

test('replaces the placeholders with the values given', function () {
    assert_eq('Error: panne', t('js.error', ['error' => 'panne']), 'placeholder substituted');
});

test('returns the key itself when it does not exist', function () {
    // Visible without being fatal: the page stays readable and the gap is obvious.
    assert_eq('cle.inexistante', t('cle.inexistante'), 'key returned as-is');
});

test('t_html escapes the translation before inserting HTML into it', function () {
    // An absent key comes back as itself, which gives a subject holding the two
    // placeholders without tying this test to a string the interface may
    // reword.
    $out = t_html('{user} & {logout}', [
        '{user}' => '<strong>alice</strong>',
        '{logout}' => '<a href="logout.php">sortir</a>',
    ]);
    assert_contains('<strong>alice</strong>', $out, 'fragment inserted as-is');
    assert_contains('<a href="logout.php">sortir</a>', $out, 'link inserted as-is');
    assert_contains('&amp;', $out, 'the translation itself is escaped');
});

test('t_html neutralises HTML coming from the translation', function () {
    // A translation is data like any other: it must not be able to introduce a
    // tag, even when dropped in by an inattentive operator.
    assert_eq('cle.&lt;script&gt;', t_html('cle.<script>'), 'tag escaped');
});

test('the strings published to the JavaScript are JSON without the "js." prefix', function () {
    $published = json_decode(client_strings(), true);
    assert_true(is_array($published), 'valid JSON');
    assert_eq('Encrypting…', $published['encrypting'] ?? null, 'key stripped of its prefix');
    assert_true(!isset($published['js.encrypting']), 'prefix removed');
    assert_true(!isset($published['error.not_found']), 'only the "js." keys are published');
});

test('French punctuation never starts a line on its own', function () {
    // A narrow screen breaks lines at ordinary spaces.
    foreach (load_lang('fr') as $key => $text) {
        assert_true(preg_match('/ [:;?!»]|« |\'/u', $text) === 0, "$key: \"$text\"");
    }
});
