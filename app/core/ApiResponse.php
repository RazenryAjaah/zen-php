<?php

namespace App\Core;

/**
 * Standardized REST API Response Trait.
 *
 * Returns unsent `Response` instances (never calls `exit;`) so Onion Middleware
 * (RequestId, ETag, Idempotency, AccessLog, SecurityHeaders) execute cleanly.
 *
 * Standard Envelope:
 *  Success: { success: true, status_code: 200, message: "...", data: ..., [links: ...], meta: { request_id, timestamp, ... } }
 *  Error:   { success: false, status_code: 4xx/5xx, error_code: "...", message: "...", [errors: ...], meta: { request_id, timestamp } }
 */
trait ApiResponse
{
    protected function json(array $payload, int $statusCode = 200, array $headers = []): Response
    {
        return Response::make()->withJson($payload, $statusCode, $headers);
    }

    protected function sendSuccess(
        mixed $data = null,
        string $message = 'Success',
        int $statusCode = 200,
        array $meta = [],
        array $headers = []
    ): Response {
        return Response::apiSuccess($data, $message, $statusCode, $meta, [], $headers);
    }

    protected function sendCreated(
        mixed $data = null,
        string $message = 'Resource created successfully',
        array $meta = [],
        array $headers = []
    ): Response {
        return Response::apiSuccess($data, $message, 201, $meta, [], $headers);
    }

    protected function sendNoContent(array $headers = []): Response
    {
        return Response::apiNoContent($headers);
    }

    /**
     * Send a standardized paginated collection response (accepts output of ApiResource::paginated() or ApiQuery::paginate()).
     */
    protected function sendPaginated(
        array $paginated,
        string $message = 'Success',
        array $extraMeta = [],
        array $headers = []
    ): Response {
        $items = $paginated['data'] ?? [];
        $links = is_array($paginated['links'] ?? null) ? $paginated['links'] : [];
        $meta = $extraMeta;

        if (isset($paginated['pagination']) && is_array($paginated['pagination'])) {
            $meta['pagination'] = $paginated['pagination'];
        } elseif (isset($paginated['meta']) && is_array($paginated['meta'])) {
            if (isset($paginated['meta']['next_cursor']) || isset($paginated['meta']['has_more'])) {
                $meta['cursor'] = $paginated['meta'];
            } else {
                $meta['pagination'] = $paginated['meta'];
            }
        }

        return Response::apiSuccess($items, $message, 200, $meta, $links, $headers);
    }

    protected function sendError(
        string $message = 'Error',
        mixed $errors = null,
        int $statusCode = 400,
        ?string $errorCode = null,
        array $headers = []
    ): Response {
        return Response::apiError($message, $statusCode, $errorCode, $errors, [], $headers);
    }

    protected function sendValidationError(
        array $errors,
        string $message = 'Validation failed'
    ): Response {
        return $this->sendError($message, $errors, 422, 'VALIDATION_ERROR');
    }

    protected function sendUnauthorized(
        string $message = 'Unauthorized access',
        string $errorCode = 'UNAUTHORIZED'
    ): Response {
        return $this->sendError($message, null, 401, $errorCode, ['WWW-Authenticate' => 'Bearer']);
    }

    protected function sendForbidden(
        string $message = 'Access forbidden',
        string $errorCode = 'FORBIDDEN'
    ): Response {
        return $this->sendError($message, null, 403, $errorCode);
    }

    protected function sendNotFound(
        string $message = 'Resource not found',
        string $errorCode = 'NOT_FOUND'
    ): Response {
        return $this->sendError($message, null, 404, $errorCode);
    }

    protected function sendConflict(
        string $message = 'Resource conflict',
        string $errorCode = 'CONFLICT'
    ): Response {
        return $this->sendError($message, null, 409, $errorCode);
    }

    protected function sendTooManyRequests(
        string $message = 'Too many requests',
        int $retryAfter = 60
    ): Response {
        return $this->sendError($message, null, 429, 'RATE_LIMITED', ['Retry-After' => (string) $retryAfter]);
    }
}
