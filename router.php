<?php
/**
 * Router for PHP's built-in server (used on Railway).
 * Lets normal requests through to the bot and blocks paths that must never
 * be served as plain text (.env, logs, backups, archives, docs).
 */

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$path = rtrim($path, '/') ?: '/';

$blockedDirs = ['/backups', '/.git', '/vendor', '/node_modules'];
foreach ($blockedDirs as $dir) {
    if ($path === $dir || str_starts_with($path, $dir . '/')) {
        http_response_code(404);
        exit('Not found');
    }
}

$base = strtolower(basename($path));
$ext  = strtolower(pathinfo($base, PATHINFO_EXTENSION));

$blockedExt = [
    'env', 'log', 'sql', 'sqlite', 'db', 'zip', 'rar', 'tar', 'gz', 'enc',
    'md', 'json', 'lock', 'sh', 'bak', 'ini', 'yml', 'yaml', 'dist', 'txt',
];

if ($base === '' || str_starts_with($base, '.') || in_array($ext, $blockedExt, true)) {
    http_response_code(404);
    exit('Not found');
}

return false; // serve the file as usual (PHP files are executed by the server)
