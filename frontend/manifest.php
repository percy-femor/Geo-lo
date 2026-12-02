<?php
// Geo-Lo PWA manifest. A single endpoint serves two installable "apps" so each
// one launches on the right screen: the worker check-in page, or the
// organization-admin console. The page picks a flavour with ?app=worker|admin.
$app = ($_GET['app'] ?? 'worker') === 'admin' ? 'admin' : 'worker';

$apps = [
    'worker' => [
        'name' => 'Geo-Lo Attendance',
        'short_name' => 'Geo-Lo',
        'description' => 'Location-aware check-in for workers.',
        'start_url' => 'worker.php',
        'orientation' => 'portrait',
    ],
    'admin' => [
        'name' => 'Geo-Lo Admin',
        'short_name' => 'Geo-Lo Admin',
        'description' => 'Manage your organization\'s workers and attendance.',
        'start_url' => 'admin.php',
        'orientation' => 'any',
    ],
];
$cfg = $apps[$app];

$manifest = [
    // A stable id per app keeps the two installs separate on the same device.
    'id' => $cfg['start_url'],
    'name' => $cfg['name'],
    'short_name' => $cfg['short_name'],
    'description' => $cfg['description'],
    'start_url' => $cfg['start_url'],
    // Relative scope resolves against this file, so it stays inside /app/ (or
    // /Geo-lo/frontend/ under XAMPP) no matter where the app is mounted.
    'scope' => './',
    'display' => 'standalone',
    'display_override' => ['standalone', 'minimal-ui'],
    'orientation' => $cfg['orientation'],
    'background_color' => '#071a13',
    'theme_color' => '#10b981',
    'lang' => 'en',
    'dir' => 'ltr',
    'categories' => ['business', 'productivity'],
    'icons' => [
        ['src' => 'icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'icons/icon-maskable-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'],
        ['src' => 'icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
];

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache, max-age=0');
echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
