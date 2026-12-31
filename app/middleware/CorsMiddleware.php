<?php

namespace App\Middleware;

use App\Core\Request;

class CorsMiddleware
{
    public static function handle(?Request $request = null): void
    {
        if (headers_sent()) {
            return;
        }

        $allowedOriginsRaw = getenv('CORS_ALLOWED_ORIGINS') ?: '*';
        $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if (trim($allowedOriginsRaw) === '*') {
            header('Access-Control-Allow-Origin: *');
            // Fetch spec forbids pairing Access-Control-Allow-Origin: * with Credentials: true
        } else {
            $allowedList = array_map('trim', explode(',', $allowedOriginsRaw));
            if ($requestOrigin !== '' && in_array($requestOrigin, $allowedList, true)) {
                header('Access-Control-Allow-Origin: ' . str_replace(["\r", "\n"], '', $requestOrigin));
                header('Access-Control-Allow-Credentials: true');
                header('Vary: Origin');
            }
        }

        header('Access-Control-Max-Age: 86400');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Api-Key, X-CSRF-TOKEN, X-Request-ID, X-Inertia');
        header('Access-Control-Expose-Headers: X-Request-ID, X-RateLimit-Limit, X-RateLimit-Remaining');
    }
}
