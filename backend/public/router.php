<?php

declare(strict_types=1);

/**
 * Router script for PHP built-in web server (`php -S 127.0.0.1:8000 -t public public/router.php`).
 * Serves real static files under /frontend/* directly and forwards SPA + /api/* to index.php.
 */
$uri = urldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$publicPath = __DIR__ . $uri;

if ($uri !== '/' && is_file($publicPath)) {
    return false;
}

require __DIR__ . '/index.php';
