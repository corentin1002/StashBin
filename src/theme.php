<?php
// Light or dark: the system's choice, unless this browser has made its own.
declare(strict_types=1);

const THEMES = ['auto', 'light', 'dark'];

function asked_theme(): ?string
{
    $asked = field($_GET, 'theme');
    return in_array($asked, THEMES, true) ? $asked : null;
}

function theme_cookie(): string
{
    return config()['session_name'] . '_theme';
}

function theme(): string
{
    $kept = field($_COOKIE, theme_cookie());
    return asked_theme() ?? (in_array($kept, THEMES, true) ? $kept : 'auto');
}

// Kept for a year in this browser, and nowhere else. Following the system is
// what happens without a cookie.
function theme_headers(): void
{
    $asked = asked_theme();
    if ($asked !== null) {
        setcookie(theme_cookie(), $asked, ['expires' => $asked === 'auto' ? 1 : time() + 365 * 86400] + cookie_options());
    }
}

// When what belongs to $scheme, "light" or "dark", applies under $theme. The
// element carries data-scheme, by which theme.js finds it to say the same.
function scheme_media(string $scheme, string $theme): string
{
    // On a screen only: on paper, light text is hardly there.
    $media = $theme === 'auto' ? "screen and (prefers-color-scheme: $scheme)" : ($theme === $scheme ? 'screen' : 'not all');
    return 'data-scheme="' . $scheme . '" media="' . $media . '"';
}

// Links, for a page without a script; theme.js changes the colours in place.
// $reload is false when following one would lose what the page shows: the menu
// then waits for the script.
function theme_menu(array $query, string $theme, bool $reload): string
{
    $label = e(t('theme.label') . ', ' . t("theme.$theme"));
    $html = '<details name="menu" class="menu' . ($reload ? '' : ' hidden') . '" id="themes" data-label="' . e(t('theme.label')) . '">'
        . '<summary aria-label="' . $label . '" title="' . $label . '"><i class="contrast"></i></summary><div>';
    foreach (THEMES as $choice) {
        $html .= '<a href="?' . e(http_build_query(['theme' => $choice] + $query)) . '" data-theme="' . $choice . '"'
            . ($choice === $theme ? ' aria-current="true"' : '') . '>' . e(t("theme.$choice")) . '</a>';
    }
    return $html . '</div></details>';
}
