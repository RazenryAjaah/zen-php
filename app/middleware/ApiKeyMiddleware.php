<?php

namespace App\Middleware;

use App\Core\Config;
use App\Core\Exceptions\HttpException;
use App\Core\Request;

/**
 * Server-to-Server / Microservice API Key Authentication Middleware.
 *
 * Accepts header `X-API-Key: <key>` (or `?api_key=<key>`).
 * Keys can be configured in `API_KEYS` env or `config/api.php` as:
 *   - Plain key:       `zen_live_abc123`
 *   - Named client:    `billing-service:zen_live_abc123`
 *   - Hashed key:      `sha256:<hex-sha256-of-key>` or `billing-service:sha256:<hex>`
 */
class ApiKeyMiddleware
{
    public function handle(Request $request, callable $next, ?string $requiredClient = null): mixed
    {
        $provided = $request->apiKey();
        if ($provided === null || $provided === '') {
            throw new HttpException(401, 'Missing API key. Send via X-API-Key header.', [], null, null, 'MISSING_API_KEY');
        }

        $configured = Config::get('api.keys', []);
        if (empty($configured)) {
            $envKeys = trim((string) (getenv('API_KEYS') ?: ''));
            if ($envKeys !== '') {
                $configured = array_values(array_filter(array_map('trim', explode(',', $envKeys))));
            }
        }

        $matchedClient = null;
        $providedHash = hash('sha256', $provided);

        foreach ($configured as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }

            $clientName = 'default';
            $secretPart = $entry;

            if (str_contains($entry, ':') && !str_starts_with($entry, 'sha256:')) {
                [$clientName, $secretPart] = explode(':', $entry, 2);
            }

            $isMatch = str_starts_with($secretPart, 'sha256:')
                ? hash_equals(strtolower(substr($secretPart, 7)), $providedHash)
                : hash_equals($secretPart, $provided);

            if ($isMatch) {
                $matchedClient = $clientName;
                break;
            }
        }

        if ($matchedClient === null) {
            throw new HttpException(401, 'Invalid API key.', [], null, null, 'INVALID_API_KEY');
        }

        if ($requiredClient !== null && $requiredClient !== '' && $matchedClient !== $requiredClient) {
            throw new HttpException(403, 'API key is not authorized for this resource.', [], null, null, 'FORBIDDEN_API_KEY');
        }

        $request->setAttribute('api_key_client', $matchedClient);
        return $next($request);
    }
}
