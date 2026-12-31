<?php

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;

/**
 * Automatic ETag & Conditional GET (`If-None-Match` -> `304 Not Modified`) Middleware.
 * Saves mobile bandwidth and CPU by avoiding re-transmission of unchanged JSON payloads.
 */
class ETagMiddleware
{
    public function handle(Request $request, callable $next): mixed
    {
        $response = $next($request);

        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return $response;
        }

        if (!$response instanceof Response || $response->getStatusCode() !== 200) {
            return $response;
        }

        $content = $response->getContent();
        // Exclude volatile `meta.timestamp` and `meta.request_id` when computing content ETag for JSON APIs!
        $hashSource = $content;
        $decoded = $response->getJson();
        if (is_array($decoded)) {
            $stable = $decoded;
            if (isset($stable['meta']) && is_array($stable['meta'])) {
                unset($stable['meta']['timestamp'], $stable['meta']['request_id']);
            }
            $hashSource = (string) json_encode($stable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $etag = 'W/"' . substr(hash('sha256', $hashSource), 0, 24) . '"';
        $response->header('ETag', $etag);
        if (!$response->hasHeader('Cache-Control')) {
            $response->header('Cache-Control', 'no-cache');
        }

        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === '*')) {
            return Response::make('', 304, [
                'ETag'          => $etag,
                'Cache-Control' => (string) $response->getHeader('Cache-Control', 'no-cache'),
            ]);
        }

        return $response;
    }
}
