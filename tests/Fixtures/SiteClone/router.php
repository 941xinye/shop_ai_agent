<?php

// Disposable loopback preview. Never serve the SQLite database, PHP sources or admin area.
if (PHP_SAPI !== 'cli-server' || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:19876') {
    http_response_code(403);
    exit;
}
$path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
if ($path === '/' || $path === '/index.php') {
    if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'http://127.0.0.1:19876') {
        http_response_code(403);
        exit;
    }

    return false;
}
if (! str_contains($path, '..') && preg_match('~^/wp-(?:includes|content/(?:themes|plugins|uploads))/[a-zA-Z0-9_./@-]+\.(?:css|js|mjs|woff2?|ttf|gif|jpe?g|png|webp|svg|ico)$~D', $path)) {
    return false;
}
http_response_code(404);
