<?php

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;

/**
 * Forces JSON negotiation on API routes even when clients omit `Accept: application/json`.
 */
class ForceJsonMiddleware
{
    public function handle(Request $request, callable $next): mixed
    {
        $request->forceJson(true);
        $response = $next($request);

        if ($response instanceof Response) {
            if ($response->getStatusCode() !== 204 && $response->getStatusCode() !== 304 && !$response->hasHeader('Content-Type')) {
                $response->header('Content-Type', 'application/json; charset=utf-8');
            }
            if ($request->requestId() && !$response->hasHeader('X-Request-ID')) {
                $response->header('X-Request-ID', $request->requestId());
            }
        }

        return $response;
    }
}
