<?php

namespace App\Core;

use App\Core\Exceptions\HttpException;

class Response implements \ArrayAccess
{
    protected int $statusCode = 200;
    protected array $headers = [];
    protected mixed $content = '';
    protected bool $sent = false;
    protected ?array $jsonPayload = null;

    public function __construct(mixed $content = '', int $status = 200, array $headers = [])
    {
        $this->content = $content;
        $this->statusCode = $status;
        $this->headers = $headers;
    }

    public static function make(mixed $content = '', int $status = 200, array $headers = []): static
    {
        return new static($content, $status, $headers);
    }

    /**
     * Build a standardized REST API success Response (unsent until Route::resolve() finishes all Onion Middleware).
     */
    public static function apiSuccess(
        mixed $data = null,
        string $message = 'Success',
        int $status = 200,
        array $meta = [],
        array $links = [],
        array $headers = []
    ): static {
        $payload = [
            'success'     => true,
            'status_code' => $status,
            'message'     => $message,
            'data'        => $data,
        ];

        if (!empty($links)) {
            $payload['links'] = $links;
        }

        $payload['meta'] = self::buildStandardMeta($meta);

        return self::make()->withJson($payload, $status, $headers);
    }

    /**
     * Build a standardized REST API error Response with machine-readable `error_code` and request metadata.
     */
    public static function apiError(
        string $message = 'Error',
        int $status = 400,
        ?string $errorCode = null,
        mixed $errors = null,
        array $meta = [],
        array $headers = []
    ): static {
        $payload = [
            'success'     => false,
            'status_code' => $status,
            'error_code'  => $errorCode ?: HttpException::defaultErrorCode($status),
            'message'     => $message,
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        $payload['meta'] = self::buildStandardMeta($meta);

        return self::make()->withJson($payload, $status, $headers);
    }

    /**
     * RFC 9110 compliant 204 No Content response (unsent, empty body).
     */
    public static function apiNoContent(array $headers = []): static
    {
        return self::make('', 204, $headers);
    }

    protected static function buildStandardMeta(array $extra = []): array
    {
        $requestId = null;
        try {
            $requestId = Request::capture()->requestId();
        } catch (\Throwable) {
            $requestId = null;
        }

        $base = array_filter([
            'request_id' => $requestId,
            'timestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
        ], static fn($v) => $v !== null && $v !== '');

        return array_merge($base, $extra);
    }

    public function status(int $code): static
    {
        $this->statusCode = $code;
        return $this;
    }

    public function header(string $key, string $value): static
    {
        $this->headers[$key] = $value;
        return $this;
    }

    public function withHeaders(array $headers): static
    {
        foreach ($headers as $k => $v) {
            $this->headers[$k] = $v;
        }
        return $this;
    }

    public function getHeader(string $key, mixed $default = null): mixed
    {
        foreach ($this->headers as $name => $val) {
            if (strcasecmp($name, $key) === 0) {
                return $val;
            }
        }
        return $default;
    }

    public function hasHeader(string $key): bool
    {
        return $this->getHeader($key) !== null;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;
        $this->jsonPayload = null;
        return $this;
    }

    /**
     * Prepare a JSON response WITHOUT echoing immediately so Onion Middleware can inspect/modify headers & body.
     */
    public function withJson(mixed $data = [], int $status = 200, array $headers = []): static
    {
        $this->statusCode = $status;
        $this->withHeaders($headers);
        $this->header('Content-Type', 'application/json; charset=utf-8');
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->content = $encoded === false ? '{}' : $encoded;
        $this->jsonPayload = is_array($data) ? $data : null;
        return $this;
    }

    public function json(mixed $data = [], int $status = 200, array $headers = []): string
    {
        $this->withJson($data, $status, $headers);
        return $this->send();
    }

    public function html(string $html, int $status = 200, array $headers = []): string
    {
        $this->statusCode = $status;
        $this->withHeaders($headers);
        $this->header('Content-Type', 'text/html; charset=utf-8');
        $this->content = $html;
        return $this->send();
    }

    public function text(string $text, int $status = 200, array $headers = []): string
    {
        $this->statusCode = $status;
        $this->withHeaders($headers);
        $this->header('Content-Type', 'text/plain; charset=utf-8');
        $this->content = $text;
        return $this->send();
    }

    public function noContent(int $status = 204): string
    {
        $this->statusCode = $status;
        $this->content = '';
        return $this->send();
    }

    public function redirect(string $url, int $status = 302): void
    {
        if (str_starts_with($url, '/')) {
            $url = baseUrl($url);
        }
        $this->statusCode = $status;
        $this->header('Location', $url);
        $this->send();
        if (!self::isTesting()) {
            exit;
        }
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getContent(): string
    {
        return (string) $this->content;
    }

    public function getJson(): ?array
    {
        if ($this->jsonPayload !== null) {
            return $this->jsonPayload;
        }
        $raw = (string) $this->content;
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $this->jsonPayload = $decoded;
            return $decoded;
        }
        return null;
    }

    public function isSent(): bool
    {
        return $this->sent;
    }

    public function send(): string
    {
        $output = (string) $this->content;
        if ($this->sent) {
            return $output;
        }
        $this->sent = true;

        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                $cleanVal = str_replace(["\r", "\n"], '', (string)$value);
                header("{$name}: {$cleanVal}");
            }
        }

        if (!self::isTesting() && $this->statusCode !== 204 && $this->statusCode !== 304) {
            echo $output;
        }

        return $output;
    }

    public static function isTesting(): bool
    {
        return PHP_SAPI === 'cli'
            && (defined('PHPUNIT_COMPOSER_INSTALL') || defined('PEST') || getenv('APP_ENV') === 'testing');
    }

    // --- ArrayAccess (read-only access to decoded JSON payload for ergonomic tests & legacy callers) ---

    public function offsetExists(mixed $offset): bool
    {
        $data = $this->getJson();
        return is_array($data) && array_key_exists($offset, $data);
    }

    public function offsetGet(mixed $offset): mixed
    {
        $data = $this->getJson();
        return is_array($data) ? ($data[$offset] ?? null) : null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('Response JSON payload is immutable via ArrayAccess.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('Response JSON payload is immutable via ArrayAccess.');
    }
}
