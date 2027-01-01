<?php
// Escaping, and the pieces of markup shared by several pages.
declare(strict_types=1);

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

// Dates are shown in UTC, and say so. The server's timezone is nobody's in
// particular, and a reader's access is worth timing against a fixed reference
// rather than against wherever the machine happens to think it is.
function utc_stamp(?int $stamp): string
{
    return $stamp === null ? t('secrets.unknown') : gmdate('Y-m-d H:i', $stamp) . ' UTC';
}

// A date the browser rewrites into the reader's own timezone, which the server
// has no way of knowing. The element carries the instant for the script and
// as text, so a page served without JavaScript still shows a date,
// in UTC, and says which.
//
// Returns HTML, hence the escaping here rather than at the call site; the values
// are numeric, but a helper that returns markup should never depend on that.
function time_tag(?int $stamp): string
{
    if ($stamp === null) {
        return e(t('secrets.unknown'));
    }
    return '<time datetime="' . e(gmdate('c', $stamp)) . '" data-stamp="' . $stamp . '">'
        . e(utc_stamp($stamp)) . '</time>';
}

function human_bytes(int|float $bytes): string
{
    foreach (['B', 'KiB', 'MiB'] as $unit) {
        if ($bytes < 1024) {
            return round($bytes, 1) . " $unit";
        }
        $bytes = $bytes / 1024;
    }
    return round($bytes, 1) . ' GiB';
}

// This page in each language of src/lang/. The links are relative to the address
// in use, and keep what it asks for.
function language_menu(array $query): string
{
    $html = '<details name="menu" class="menu" id="languages"><summary aria-label="' . e(t('language.label') . ', ' . language_name(locale()))
        . '" data-code="' . e(strtoupper(locale())) . '"><span>' . e(language_name(locale())) . '</span></summary><div>';
    foreach (available_locales() as $locale) {
        $html .= '<a href="?' . e(http_build_query(['lang' => $locale] + $query)) . '" lang="' . e($locale) . '"'
            . ($locale === locale() ? ' aria-current="true"' : '') . '>' . e(language_name($locale)) . '</a>';
    }
    return $html . '</div></details>';
}

// Where the source code is, for the about page.
const PROJECT_URL = 'https://github.com/corentin1002/StashBin';

// The latest release, as CHANGELOG.md dates it: a test holds the two together.
const STASHBIN_VERSION = '1.6.0';

// The bar at the top of every page. Somebody signed in gets the way to the other
// pages, with the one named by $current marked; a visitor gets the
// theme and the languages alone.
function topbar(?array $user, string $current, bool $languages): string
{
    $lang = e(lang_param());
    $entry = static fn (string $page, string $label, string $class = ''): string
        => '<a' . $class . ' href="' . $page . '.php' . $lang . '"'
        . ($page === $current ? ' aria-current="page"' : '') . '>' . e(t($label)) . '</a>';
    $link = static fn (string $page, string $label): string => $entry($page, $label, ' class="tab"');

    $brand = '<img src="assets/icon.svg" alt="" width="24" height="24">StashBin';
    $html = '<header class="topbar"><div>';
    // A theme asked for by the address is already kept: the other links drop it.
    $query = array_diff_key($_GET, ['theme' => true]);
    $menus = '<div class="menus">' . theme_menu($query, theme(), $languages) . ($languages ? language_menu($query) : '');
    if ($user === null) {
        return $html . '<span class="brand">' . $brand . '</span>' . $menus . "</div></div></header>\n";
    }
    $html .= '<a class="brand" href="index.php' . $lang . '">' . $brand . '</a>'
        . '<nav class="tabs" aria-label="' . e(t('nav.label')) . '">'
        . $link('index', 'nav.create') . $link('secrets', 'nav.secrets')
        . ($user['is_admin'] ? $link('admin', 'nav.admin') : '') . '</nav>';
    // The menus share a name, by which the browser keeps a single one open.
    // Signing out changes something, so it is a form; the rest are links, so
    // that a middle click or a new tab keeps working.
    return $html . $menus . '<details name="menu" class="menu" id="account-menu"><summary><span>' . e($user['username']) . '</span></summary><div>'
        . $entry('account', 'nav.account') . (api_open(config()) || has_tokens((int) $user['id']) ? $entry('tokens', 'nav.tokens') : '')
        . '<button type="button" class="hidden" data-install>' . e(t('nav.install')) . '</button>'
        . '<form method="post" action="logout.php' . $lang . '">'
        . '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'
        . '<button type="submit">' . e(t('nav.logout')) . "</button></form></div></details></div></div></header>\n";
}

// A page of the documentation, for the version installed here, in French for
// whoever reads the site in French.
function documentation_url(string $name, ?string $locale = null): string
{
    return PROJECT_URL . '/blob/' . STASHBIN_VERSION . "/docs/$name" . (($locale ?? locale()) === 'fr' ? '.fr' : '') . '.md';
}

// The parts of the administration.
function admin_tabs(string $current): string
{
    $html = '<nav class="subtabs" aria-label="' . e(t('nav.admin')) . '">';
    foreach (['admin' => 'nav.status', 'users' => 'nav.users', 'invitations' => 'nav.invitations'] as $page => $label) {
        $html .= '<a class="tab" href="' . $page . '.php' . e(lang_param()) . '"'
            . ($page === $current ? ' aria-current="page"' : '') . '>' . e(t($label)) . '</a>';
    }
    return $html . "</nav>\n";
}

// The address of a script or a stylesheet, which changes with the file: a page
// is never kept by the browser, and so never runs with yesterday's script. What
// that script imports has no such address: DEPLOYMENT.md has the web server ask
// for those to be checked each time.
function asset(string $file): string
{
    return "assets/$file?v=" . dechex((int) @filemtime(dirname(__DIR__) . "/public/assets/$file"));
}

// Everything before a page's own content, and everything after it. The title is
// a dictionary key; $head goes into <head> as it is. $width is "", "reading" or
// "narrow". $languages is false when loading the page again would lose what it
// shows, such as a link given only once.
//
// The strings the script needs travel in an attribute of <body>: the content
// security policy forbids the inline script that would otherwise carry them.
function page_start(
    string $title,
    ?array $user = null,
    string $current = '',
    string $width = '',
    string $head = '',
    bool $languages = true
): string {
    return '<!doctype html>
<html lang="' . e(locale()) . '">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . e(t($title)) . '</title>
<meta name="theme-color" content="#ffffff" ' . scheme_media('light', theme()) . '>
<meta name="theme-color" content="#1a2124" ' . scheme_media('dark', theme()) . '>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="manifest" href="manifest.php?lang=' . e(locale()) . '">
<link rel="stylesheet" href="' . asset('style.css') . '">
<link rel="stylesheet" href="' . asset('dark.css') . '" ' . scheme_media('dark', theme()) . '>
<link rel="stylesheet" href="' . asset('app.css') . '">
' . $head . '</head>
<body data-i18n="' . e(client_strings()) . '">
' . topbar($user, $current, $languages) . '<main class="' . trim('stack ' . $width) . '">
';
}

// $script names a module of assets/js/, for the pages that need one. The link
// opens beside the page: what this one shows may be there only once.
function page_end(?string $script = null): string
{
    return "</main>\n"
        . '<footer><a href="about.php' . e(lang_param()) . '" target="_blank" rel="noopener">' . e(t('nav.about')) . "</a></footer>\n"
        . ($script === null ? '' : '<script type="module" src="' . asset("js/$script.js") . '"></script>' . "\n")
        . "</body>\n</html>\n";
}

// The level is written out: a colour alone says nothing to whoever cannot see
// it.
function check_list(array $checks): string
{
    $html = '<ul class="checks">';
    foreach ($checks as $name => $check) {
        $html .= '<li class="check" data-check="' . e($name) . '" data-level="' . $check['level'] . '">'
            . '<span class="badge">' . e(t('admin.level_' . $check['level'])) . '</span>'
            . '<div><strong>' . e(t('health.' . $name)) . '</strong>'
            . '<p>' . e(t('health.' . $check['message'], $check['vars'] ?? [])) . '</p></div></li>';
    }
    return $html . "</ul>\n";
}

// What take_notice() returned, if anything.
function notice_line(?array $notice): string
{
    return $notice === null ? '' : '<p class="' . ($notice['refused'] ? 'error' : 'ok')
        . '" id="notice" role="status">' . e(t($notice['message'], $notice['vars']))
        . (($notice['also'] ?? []) === [] ? '' : ' ' . e(t(...$notice['also']))) . "</p>\n";
}

// A question asked before acting. It is opened by a button carrying
// command="show-modal" and commandfor="$id"; $confirm is the markup of the
// button that goes ahead. Cancelling has the focus, so that Enter does nothing.
function confirm_dialog(string $id, string $title, string $text, string $confirm): string
{
    $id = e($id);
    return '<dialog id="' . $id . '" role="alertdialog" aria-labelledby="' . $id . '-title" aria-describedby="' . $id . '-text">'
        . '<h2 id="' . $id . '-title">' . e($title) . '</h2><p id="' . $id . '-text">' . e($text) . '</p>'
        . '<div class="actions"><button type="button" class="quiet" command="close" commandfor="' . $id . '" autofocus>'
        . e(t('nav.cancel')) . '</button>' . $confirm . "</div></dialog>\n";
}

// Copies what a field holds. Its name ends with that of the field, whose label has to
// carry the identifier "$field-label": several buttons of a page would otherwise all
// be announced as "Copy".
function copy_button(string $field, string $class = ''): string
{
    return '<button type="button" id="' . $field . '-copy" class="copy ' . $class . '" data-copy="' . $field
        . '" aria-labelledby="' . $field . '-copy ' . $field . '-label">' . e(t('create.copy')) . '</button>';
}

// What to say when the script of a page that needs one never runs, because something
// of it did not arrive. The stylesheet shows it after a while, and the script, once
// there, removes it: see assets/js/arrived.js.
function unfinished_notice(): string
{
    return '<p class="warn late" id="unfinished">' . e(t('page.unfinished')) . "</p>\n";
}

// The eye that shows what a password field holds. An icon rather than a word: it
// shares the line with the field, on a screen with little room for either. Both its
// names live under "js.", because the script swaps them. The two glyphs are both
// here and the stylesheet picks one from aria-pressed: nothing is drawn that the
// accessible name does not already say, which ends with that of the field, as for
// copy_button().
function reveal_button(string $field): string
{
    $name = e(t('js.show_password'));
    return <<<HTML
    <button type="button" id="$field-reveal" class="quiet reveal" data-reveal="$field" aria-pressed="false" aria-label="$name"
            aria-labelledby="$field-reveal $field-label" title="$name">
      <svg class="icon-show" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"
           fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
        <circle cx="12" cy="12" r="3"></circle>
      </svg>
      <svg class="icon-hide" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"
           fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
        <line x1="1" y1="1" x2="23" y2="23"></line>
      </svg>
    </button>
    HTML;
}
