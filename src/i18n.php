<?php
// Which language to serve, and the strings of src/lang/ in that language.
declare(strict_types=1);

// The languages on offer: one file per language in src/lang/. Adding one means
// dropping a file there, without touching the code.
function available_locales(): array
{
    static $locales = null;
    if ($locales === null) {
        $locales = [];
        foreach (glob(__DIR__ . '/lang/*.php') ?: [] as $file) {
            $locales[] = basename($file, '.php');
        }
        sort($locales);
    }
    return $locales;
}

// The language whose keys all exist, and from which an incomplete translation
// borrows what it lacks. It is also the only file whose presence is guaranteed:
// StashBin's interface strings are authored in French, and the other languages
// translate them.
//
// To be distinguished from fallback_locale(), which is the language *served*
// when nothing matches. The two started out conflated, and separating them is
// what allows English to be served by default without losing the key-by-key
// fallback.
function reference_locale(): string
{
    return 'fr';
}

// The language served when negotiation finds nothing. A configuration value
// matching no file would fall back to an empty dictionary: better the reference
// language, which is always present.
function fallback_locale(): string
{
    $configured = strtolower(strtr((string) config()['default_locale'], '_', '-'));
    // "en-US" is served as "en", as it is for a visitor who asks for it.
    foreach ([$configured, explode('-', $configured)[0]] as $locale) {
        if (in_array($locale, available_locales(), true)) {
            return $locale;
        }
    }
    return reference_locale();
}

// Breaks an Accept-Language header down into tags sorted by decreasing
// quality. Anything not shaped like a language tag is ignored rather than made
// to fail negotiation: the header is not under our control, and "*" itself has
// nothing to match here.
function parse_accept_language(string $header): array
{
    $tags = [];
    foreach (explode(',', $header) as $part) {
        $bits = explode(';', trim($part));
        $tag = strtolower(trim($bits[0]));
        if (!preg_match('/^[a-z]{1,8}(-[a-z0-9]{1,8})*$/', $tag)) {
            continue;
        }
        $q = 1.0;
        foreach (array_slice($bits, 1) as $param) {
            if (preg_match('/^\s*q\s*=\s*(\d(?:\.\d+)?)\s*$/i', $param, $m)) {
                $q = (float) $m[1];
            }
        }
        if ($q <= 0) {
            continue;
        }
        $tags[] = ['tag' => $tag, 'q' => $q];
    }
    // usort() has been stable since PHP 8.0: at equal quality the header's own
    // order is preserved, which is exactly the preference expressed.
    usort($tags, static fn(array $a, array $b) => $b['q'] <=> $a['q']);
    return array_column($tags, 'tag');
}

// Picks the language to serve: explicit choice, then Accept-Language by
// decreasing quality, then fallback.
//
// A regional tag falls back to its language — "fr-CA" is served as "fr" —
// because there are no regional variants to offer. A pure function, and
// deliberately so: it is the only way to test negotiation without building an
// HTTP request per case.
function negotiate_locale(?string $header, ?string $override, array $available, string $fallback): string
{
    if ($override !== null && in_array($override, $available, true)) {
        return $override;
    }
    foreach (parse_accept_language((string) $header) as $tag) {
        if (in_array($tag, $available, true)) {
            return $tag;
        }
        $primary = strstr($tag, '-', true);
        if ($primary !== false && in_array($primary, $available, true)) {
            return $primary;
        }
    }
    return $fallback;
}

// The language this address asks for, and the one this browser chose earlier.
// Null when there is none, or none we can serve.
function asked_locale(): ?string
{
    $asked = strtolower(trim(field($_GET, 'lang')));
    return in_array($asked, available_locales(), true) ? $asked : null;
}

function kept_locale(): ?string
{
    $kept = field($_COOKIE, locale_cookie());
    return in_array($kept, available_locales(), true) ? $kept : null;
}

function locale_cookie(): string
{
    return config()['session_name'] . '_lang';
}

function locale(): string
{
    static $locale = null;
    if ($locale === null) {
        $locale = negotiate_locale(
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null,
            asked_locale() ?? kept_locale(),
            available_locales(),
            fallback_locale(),
        );
    }
    return $locale;
}

// The language name becomes a file path: it is only read if it is shaped like a
// tag. locale() already returns known values only, but this function does not
// rely on its callers to stay safe.
function load_lang(string $locale): array
{
    if (!preg_match('/^[a-z]{1,8}(-[a-z0-9]{1,8})*$/', $locale)) {
        return [];
    }
    $file = __DIR__ . '/lang/' . $locale . '.php';
    return is_file($file) ? require $file : [];
}

// What a language calls itself. A file that does not say is shown by its tag
// rather than under the name of the language it borrows from.
function language_name(string $locale): string
{
    return load_lang($locale)['language.name'] ?? $locale;
}

// The dictionary of the language served, topped up by the fallback's and then
// the reference's: a key missing from a partial translation shows up in another
// language rather than as a raw identifier. The reference layer holds even if
// default_locale points at a translation that is itself incomplete.
function strings(?string $locale = null): array
{
    static $strings = [];
    $locale ??= locale();
    return $strings[$locale] ??= load_lang($locale)
        + load_lang(fallback_locale())
        + load_lang(reference_locale());
}

// Translates a key, replacing {placeholders} with the values given. The result
// is not escaped: that is the caller's job, as for any other string placed into
// HTML. $locale is for what somebody else will read, such as an email.
function t(string $key, array $vars = [], ?string $locale = null): string
{
    $s = strings($locale)[$key] ?? $key;
    foreach ($vars as $name => $value) {
        $s = str_replace('{' . $name . '}', (string) $value, $s);
    }
    return $s;
}

// Translates, escapes, and only then substitutes HTML fragments that are
// already safe. Order is everything: escaping after substitution would
// neutralise the very tags just inserted.
function t_html(string $key, array $fragments = []): string
{
    return strtr(e(t($key)), $fragments);
}

// Strings meant for the JavaScript, published into the page. The CSP forbids
// inline script, and a second client-side dictionary would end up diverging
// from the first: the "js." keys therefore travel in a <body> attribute.
function client_strings(): string
{
    $out = [];
    foreach (strings() as $key => $value) {
        if (str_starts_with($key, 'js.')) {
            $out[substr($key, 3)] = $value;
        }
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// Carries an explicit language choice from one page to the next, for a browser
// that keeps no cookie. It also keeps this tab in its language when another one
// has since picked a different one.
function lang_param(string $separator = '?'): string
{
    return isset($_GET['lang']) ? $separator . 'lang=' . urlencode(locale()) : '';
}

// The content depends on the language requested: without the first header, an
// intermediate cache would serve the first response it received to every
// subsequent visitor, whatever their language.
//
// A language picked from the menu is kept for a year in this browser, and
// nowhere else.
function language_headers(): void
{
    header('Vary: Accept-Language, Cookie');
    $asked = asked_locale();
    if ($asked !== null) {
        setcookie(locale_cookie(), $asked, ['expires' => time() + 365 * 86400] + cookie_options());
    }
}
