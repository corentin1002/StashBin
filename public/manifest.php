<?php
// What a browser needs to install StashBin as an application. There is no
// service worker: nothing here works offline, and one would be a place where a
// secret could be kept.
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

security_headers();
language_headers();
header('Content-Type: application/manifest+json; charset=utf-8');

$icon = static fn (string $file, int $size, string $purpose): array => [
    'src' => "assets/$file.png", 'sizes' => "{$size}x$size", 'type' => 'image/png', 'purpose' => $purpose,
];
$page = static fn (string $label, string $page): array => ['name' => t($label), 'url' => "$page.php"];

echo json_encode([
    'name' => 'StashBin',
    'short_name' => 'StashBin',
    'description' => t('about.purpose'),
    'lang' => locale(),
    'start_url' => 'index.php',
    'display' => 'standalone',
    'background_color' => '#f6f7f7',
    'theme_color' => '#0f5f66',
    'icons' => [$icon('icon-192', 192, 'any'), $icon('icon-512', 512, 'any'), $icon('icon-maskable', 512, 'maskable')],
    'shortcuts' => auth_enabled()
        ? [$page('nav.create', 'index'), $page('nav.secrets', 'secrets')]
        : [$page('nav.create', 'index')],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
