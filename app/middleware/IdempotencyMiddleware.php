<?php

namespace App\Middleware;

use App\Core\Cache;
use App\Core\Config;
use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Idempotency-Key Middleware for safe retries on mutating endpoints (checkout, payments, orders).
 *
 * Client sends `Idempotency-Key: <unique-key>`.
 *  - First request executes normally and caches status + body + payload hash.
 *  - Retried request with same key & same body replays original response with `X-Idempotent-Replayed: true`.
 *  - Retried request with same key & DIFFERENT body fails fast with HTTP 409 Conflict.
 */
class IdempotencyMiddleware
{
    public function handle(Request $request, callable $next, int|string|null $ttlSeconds = null): mixed
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return $next($request);
        }

        $key = $request->idempotencyKey();
        if ($key === null || $key === '') {
            return $next($request);
        }

        $ttl = $ttlSeconds !== null ? max(60, (int) $ttlSeconds) : (int) Config::get('api.idempotency_ttl', 86400);
        $fingerprint = hash('sha256', $request->method() . '|' . $request->path() . '|' . json_encode($request->all()));
        $cacheKey = 'idempotency:' . hash('sha256', $request->path() . '|' . $key);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            if (($cached['fingerprint'] ?? '') !== $fingerprint) {
                throw new HttpException(
                    409,
                    'Idempotency-Key was already used with a different request payload.',
                    [],
                    null,
                    null,
                    'IDEMPOTENCY_CONFLICT'
                );
            }

            return Response::make($cached['body'] ?? '', (int) ($cached['status'] ?? 200), $cached['headers'] ?? [])
                ->header('Idempotency-Key', $key)
                ->header('X-Idempotent-Replayed', 'true');
        }

        $response = $next($request);

        if ($response instanceof Response && $response->getStatusCode() < 500) {
            $response->header('Idempotency-Key', $key);
            Cache::put($cacheKey, [
                'fingerprint' => $fingerprint,
                'status'      => $response->getStatusCode(),
                'headers'     => $response->getHeaders(),
                'body'        => $response->getContent(),
            ], $ttl);
        }

        return $response;
    }
}
