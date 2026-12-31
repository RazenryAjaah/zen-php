<?php

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;

/**
 * Structured JSON API Access Logger + `X-Response-Time` Header Middleware.
 */
class ApiAccessLogMiddleware
{
    public function handle(Request $request, callable $next): mixed
    {
        $start = microtime(true);
        $response = $next($request);
        $durationMs = round((microtime(true) - $start) * 1000, 2);

        $status = $response instanceof Response ? $response->getStatusCode() : (http_response_code() ?: 200);

        if ($response instanceof Response) {
            $response->header('X-Response-Time', $durationMs . 'ms');
        } elseif (!headers_sent()) {
            header('X-Response-Time: ' . $durationMs . 'ms');
        }

        Log::info('api.request', [
            'request_id'  => $request->requestId(),
            'method'      => $request->method(),
            'path'        => $request->path(),
            'status'      => $status,
            'duration_ms' => $durationMs,
            'ip'          => $request->ip(),
            'user_id'     => Auth::guard('api')->id(),
            'api_client'  => $request->getAttribute('api_key_client'),
        ]);

        return $response;
    }
}
