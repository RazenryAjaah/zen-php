<?php

/**
 * Zen PHP Built-in Server Router (`php zen dev` / `php zen serve`).
 *
 * Ensures static files (CSS, JS, images, Vite /build/*) are served directly,
 * blocks sensitive paths & PHP execution inside /uploads/, and routes ALL
 * dynamic paths (including dotted paths like /docs/openapi.json) to index.php.
 */

$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$publicDir = __DIR__;
$filePath = realpath($publicDir . $uri);

// Block dotfiles (.env, .htaccess) and PHP execution inside /uploads/
if (preg_match('#/\.[^/]+#', $uri) || preg_match('#^/uploads/.*\.(php|phtml|phar)$#i', $uri)) {
    http_response_code(403);
    echo '403 Forbidden';
    exit;
}

// Let PHP built-in server serve genuine static files inside public/
if ($uri !== '/' && $filePath !== false && str_starts_with($filePath, $publicDir) && is_file($filePath)) {
    return false;
}

// Route everything else through Zen PHP Front Controller
require_once $publicDir . '/index.php';
