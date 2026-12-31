<?php

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Cache;
use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Response;

/**
 * Per-Route, Per-User / Per-API-Key / Per-IP Fixed-Window Rate Limiter (Onion Middleware).
 *
 * Route usage:
 *   ->middleware('throttle:60,1')   // 60 requests per 1 minute
 *   ->middleware('throttle:5,1')    // 5 requests per 1 minute (e.g. login endpoint)
 */
class RateLimitMiddleware
{
    public function handle(
        Request $request,
        callable $next,
        int|string $maxAttempts = 60,
        int|string $decayMinutes = 1
    ): mixed {
        $max = max(1, (int) $maxAttempts);
        $minutes = max(1, (int) $decayMinutes);

        // Identify caller: authenticated user > API key > client IP
        $identity = 'ip:' . $request->ip();
        $userId = Auth::guard('api')->id();
        if ($userId !== null) {
            $identity = 'user:' . $userId;
        } elseif ($request->apiKey() !== null) {
            $identity = 'apikey:' . substr(hash('sha256', $request->apiKey()), 0, 16);
        }

        // Canonical path only (excludes query string so ?1, ?2 cannot bypass limits)
        $path = $request->method() . '|' . $request->path();
        $key = 'rate_limit:' . hash('sha256', $identity . '|' . $path);

        $decaySeconds = $minutes * 60;
        $attempts = (int) Cache::get($key, 0);
        $remainingTtl = Cache::ttl($key);
        $resetAt = time() + ($remainingTtl > 0 ? $remainingTtl : $decaySeconds);

        if ($attempts >= $max) {
            $retryAfter = $remainingTtl > 0 ? $remainingTtl : $decaySeconds;
            throw new HttpException(
                429,
                "Too Many Requests. Limit hit ({$max} requests per {$minutes} min).",
                [
                    'Retry-After'           => (string) $retryAfter,
                    'X-RateLimit-Limit'     => (string) $max,
                    'X-RateLimit-Remaining' => '0',
                    'X-RateLimit-Reset'     => (string) $resetAt,
                ],
                null,
                null,
                'RATE_LIMITED'
            );
        }

        $ttl = $remainingTtl > 0 ? $remainingTtl : $decaySeconds;
        $newAttempts = $attempts + 1;
        Cache::put($key, $newAttempts, $ttl);

        $headers = [
            'X-RateLimit-Limit'     => (string) $max,
            'X-RateLimit-Remaining' => (string) max(0, $max - $newAttempts),
            'X-RateLimit-Reset'     => (string) (time() + $ttl),
        ];

        $response = $next($request);

        if ($response instanceof Response) {
            $response->withHeaders($headers);
        } elseif (!headers_sent()) {
            foreach ($headers as $h => $v) {
                header("{$h}: {$v}");
            }
        }

        return $response;
    }
}
