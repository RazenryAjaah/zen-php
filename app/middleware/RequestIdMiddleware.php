<?php

namespace App\Middleware;

use App\Core\Request;
use App\Core\Str;

/**
 * Distributed Tracing / Correlation ID Middleware (Microservices Ready).
 * Preserves incoming X-Request-ID header or generates a UUIDv4 and attaches it to responses & logs.
 */
class RequestIdMiddleware
{
    protected static ?string $currentId = null;

    public static function getId(): ?string
    {
        return static::$currentId;
    }

    public static function setId(?string $id): void
    {
        static::$currentId = $id;
    }

    public function handle(?Request $request = null): void
    {
        $request = $request ?? Request::capture();
        $incoming = $request->header('X-Request-ID');

        if (is_string($incoming) && preg_match('/^[a-zA-Z0-9._-]{8,128}$/', trim($incoming))) {
            static::$currentId = trim($incoming);
        } else {
            static::$currentId = Str::uuid();
        }

        if (!headers_sent()) {
            header('X-Request-ID: ' . static::$currentId);
        }
    }
}
