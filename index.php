<?php

require_once __DIR__ . '/app/init.php';

use App\Core\App;
use App\Core\ModuleLoader;
use App\Core\PluginManager;
use App\Core\Route;
use App\Core\Session;
use App\Middleware\RequestIdMiddleware;
use App\Middleware\SecurityHeadersMiddleware;

// Stateless API fast-path: skip PHP session I/O & file locks on `/api/*` or `ZEN_FRONTEND=api`
$reqPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$isStatelessApi = (App::frontendMode() === 'api') || str_starts_with($reqPath, '/api/');
if (!$isStatelessApi) {
    // Start hardened session (HttpOnly, SameSite=Lax, strict mode, Redis-ready)
    Session::start();
}

// Global production-ready middleware
Route::use(RequestIdMiddleware::class);
Route::use(SecurityHeadersMiddleware::class);

// Include web, API, modular, and plugin routes
require_once __DIR__ . '/routes/web.php';
require_once __DIR__ . '/routes/api.php';
if (class_exists(ModuleLoader::class)) {
    ModuleLoader::loadRoutes();
}
if (class_exists(PluginManager::class)) {
    PluginManager::loadRoutes();
}

// Resolve the requested route
Route::resolve();
