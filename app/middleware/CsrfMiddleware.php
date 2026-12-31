<?php

namespace App\Middleware;

use App\Core\Exceptions\HttpException;
use App\Core\Request;

class CsrfMiddleware
{
    public function handle(?Request $request = null): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }

        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        $request = $request ?? Request::capture();
        $method = $request->method();

        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $token = $request->post('_token')
                ?? $request->json('_token')
                ?? $request->header('X-CSRF-TOKEN')
                ?? $request->header('X-XSRF-TOKEN');

            if (!is_string($token) || !hash_equals($_SESSION['_csrf_token'], $token)) {
                throw new HttpException(
                    419,
                    'CSRF Token Mismatch / Session Expired.',
                    [],
                    'Sertakan <?= csrf_field() ?> di dalam form HTML atau kirim header X-CSRF-TOKEN pada request AJAX.'
                );
            }
        }
    }
}
