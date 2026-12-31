<?php

namespace App\Core;

class Request
{
    protected static ?self $instance = null;
    protected array $get;
    protected array $post;
    protected array $json = [];
    protected array $files = [];
    protected array $server;
    protected array $cookies;
    protected string $rawBody;
    protected array $routeParams = [];
    protected bool $forcedJson = false;
    protected array $attributes = [];

    public function __construct(
        array $query = [],
        array $request = [],
        array $files = [],
        array $server = [],
        array $cookies = [],
        ?string $rawBody = null
    ) {
        $this->get = $query;
        $this->post = $request;
        $this->server = $server;
        $this->cookies = $cookies;
        $this->rawBody = $rawBody ?? (string) @file_get_contents('php://input');

        $this->parseJson();
        $this->parseFiles($files);
    }

    public static function capture(): self
    {
        if (!static::$instance) {
            static::$instance = new static($_GET, $_POST, $_FILES, $_SERVER, $_COOKIE);
        }
        return static::$instance;
    }

    public static function setInstance(?self $request): void
    {
        static::$instance = $request;
    }

    protected function parseJson(): void
    {
        $this->json = [];
        if ($this->rawBody !== '') {
            $decoded = json_decode($this->rawBody, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $this->json = $decoded;
            }
        }
    }

    protected function parseFiles(array $files): void
    {
        $this->files = [];
        foreach ($files as $key => $fileData) {
            if (!is_array($fileData) || !isset($fileData['tmp_name'])) {
                continue;
            }
            // Support multi-file HTML inputs (`<input type="file" name="files[]" multiple>`)
            if (is_array($fileData['tmp_name'])) {
                $group = [];
                foreach ($fileData['tmp_name'] as $idx => $tmp) {
                    $group[] = new UploadedFile([
                        'name'     => $fileData['name'][$idx] ?? '',
                        'type'     => $fileData['type'][$idx] ?? '',
                        'tmp_name' => $tmp,
                        'error'    => $fileData['error'][$idx] ?? UPLOAD_ERR_NO_FILE,
                        'size'     => $fileData['size'][$idx] ?? 0,
                    ]);
                }
                $this->files[$key] = $group;
            } else {
                $this->files[$key] = new UploadedFile($fileData);
            }
        }
    }

    public function setRouteParams(array $params): static
    {
        $this->routeParams = $params;
        return $this;
    }

    public function routeParam(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    public function input(?string $key = null, mixed $default = null): mixed
    {
        $all = $this->all();
        if ($key === null) {
            return $all;
        }
        return $all[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($this->get, $this->post, $this->json);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->get[$key] ?? $default;
    }

    public function post(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $default;
    }

    public function json(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->json;
        }
        return $this->json[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    public function filled(string $key): bool
    {
        $value = $this->input($key);
        return $value !== null && $value !== '';
    }

    public function only(array $keys): array
    {
        $all = $this->all();
        $results = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $all)) {
                $results[$key] = $all[$key];
            }
        }
        return $results;
    }

    public function except(array $keys): array
    {
        $all = $this->all();
        foreach ($keys as $key) {
            unset($all[$key]);
        }
        return $all;
    }

    public function method(): string
    {
        $method = strtoupper($this->server['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'POST') {
            if (isset($this->post['_method'])) {
                return strtoupper((string)$this->post['_method']);
            }
            if (isset($this->server['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
                return strtoupper((string)$this->server['HTTP_X_HTTP_METHOD_OVERRIDE']);
            }
        }
        return $method;
    }

    public function isMethod(string $method): bool
    {
        return $this->method() === strtoupper($method);
    }

    public function path(): string
    {
        $requestUri = $this->server['REQUEST_URI'] ?? null;
        if ($requestUri !== null && $requestUri !== '') {
            $parsedPath = parse_url($requestUri, PHP_URL_PATH) ?: '/';
            // Strip base directory prefix if deployed in a subdirectory (e.g. /zen-fr/)
            $scriptDir = str_replace('\\', '/', dirname($this->server['SCRIPT_NAME'] ?? ''));
            if ($scriptDir !== '/' && $scriptDir !== '.' && $scriptDir !== '' && str_starts_with($parsedPath, $scriptDir)) {
                $stripped = substr($parsedPath, strlen($scriptDir));
                $parsedPath = $stripped === '' ? '/' : $stripped;
            }
            return '/' . trim($parsedPath, '/');
        }

        $url = $this->get['url'] ?? '/';
        return '/' . trim((string)$url, '/');
    }

    public function url(): string
    {
        return baseUrl($this->path());
    }

    public function header(string $key, mixed $default = null): mixed
    {
        $normalizedKey = 'HTTP_' . strtoupper(str_replace('-', '_', $key));
        if (isset($this->server[$normalizedKey])) {
            return $this->server[$normalizedKey];
        }
        $directKey = strtoupper(str_replace('-', '_', $key));
        if (isset($this->server[$directKey])) {
            return $this->server[$directKey];
        }
        if (isset($this->server[$key])) {
            return $this->server[$key];
        }
        return $default;
    }

    public function headers(): array
    {
        $headers = [];
        foreach ($this->server as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$headerName] = $value;
            }
        }
        return $headers;
    }

    public function bearerToken(): ?string
    {
        $header = $this->header('Authorization');
        if (is_string($header) && preg_match('/Bearer\s+(\S+)/i', $header, $matches)) {
            return $matches[1];
        }
        return null;
    }

    public function requestId(): ?string
    {
        return $this->header('X-Request-ID')
            ?? (class_exists(\App\Middleware\RequestIdMiddleware::class)
                ? \App\Middleware\RequestIdMiddleware::getId()
                : null);
    }

    /**
     * Get client IP safely. Only trusts X-Forwarded-For when TRUSTED_PROXIES is explicitly set.
     */
    public function ip(): string
    {
        $remoteAddr = $this->server['REMOTE_ADDR'] ?? '127.0.0.1';
        $trusted = getenv('TRUSTED_PROXIES');

        if ($trusted && ($trusted === '*' || in_array($remoteAddr, array_map('trim', explode(',', $trusted)), true))) {
            $forwarded = $this->server['HTTP_X_FORWARDED_FOR'] ?? null;
            if (is_string($forwarded) && $forwarded !== '') {
                return trim(explode(',', $forwarded)[0]);
            }
        }

        return $remoteAddr;
    }

    public function userAgent(): string
    {
        return (string)($this->server['HTTP_USER_AGENT'] ?? '');
    }

    public function forceJson(bool $force = true): static
    {
        $this->forcedJson = $force;
        return $this;
    }

    public function setAttribute(string $key, mixed $value): static
    {
        $this->attributes[$key] = $value;
        return $this;
    }

    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function apiKey(): ?string
    {
        $key = $this->header('X-API-Key');
        if (is_string($key) && trim($key) !== '') {
            return trim($key);
        }
        $queryKey = $this->get('api_key');
        return is_string($queryKey) && trim($queryKey) !== '' ? trim($queryKey) : null;
    }

    public function idempotencyKey(): ?string
    {
        $key = $this->header('Idempotency-Key');
        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    public function isJson(): bool
    {
        return $this->forcedJson || str_contains((string)$this->header('Content-Type', ''), 'application/json');
    }

    public function wantsJson(): bool
    {
        return $this->forcedJson
            || str_contains((string)$this->header('Accept', ''), 'application/json')
            || str_starts_with($this->path(), '/api/');
    }

    public function isAjax(): bool
    {
        return strtolower((string)$this->header('X-Requested-With', '')) === 'xmlhttprequest';
    }

    public function file(string $key): ?UploadedFile
    {
        $item = $this->files[$key] ?? null;
        if ($item instanceof UploadedFile) {
            return $item;
        }
        if (is_array($item) && isset($item[0]) && $item[0] instanceof UploadedFile) {
            return $item[0];
        }
        return null;
    }

    /**
     * Get an array of UploadedFile instances (works seamlessly for both single & multiple file inputs).
     *
     * @return UploadedFile[]
     */
    public function files(?string $key = null): array
    {
        if ($key === null) {
            $flat = [];
            foreach ($this->files as $entry) {
                if ($entry instanceof UploadedFile) {
                    $flat[] = $entry;
                } elseif (is_array($entry)) {
                    foreach ($entry as $f) {
                        if ($f instanceof UploadedFile) {
                            $flat[] = $f;
                        }
                    }
                }
            }
            return $flat;
        }

        $item = $this->files[$key] ?? null;
        if ($item instanceof UploadedFile) {
            return [$item];
        }
        return is_array($item) ? array_values(array_filter($item, fn($f) => $f instanceof UploadedFile)) : [];
    }

    public function validate(array $rules): Validator
    {
        return Validator::make($this->all(), $rules);
    }

    public function validated(array $rules, array $messages = []): array
    {
        $validator = Validator::make($this->all(), $rules, $messages);
        return $validator->validated();
    }
}
