<?php

namespace App\Core;

/**
 * Fluent Outbound HTTP Client (Microservices & External API Ready)
 *
 * Supports both static entry (`Http::withToken('...')->timeout(5)->get($url)`)
 * and instance usage (`http()->withHeaders([...])->post($url, $data)`).
 *
 * @method static static withHeaders(array $headers)
 * @method static static withToken(string $token, string $type = 'Bearer')
 * @method static static withRequestId(?string $requestId = null)
 * @method static static timeout(int $seconds)
 * @method static static baseUrl(string $baseUrl)
 * @method static HttpResponse get(string $url, array $query = [])
 * @method static HttpResponse post(string $url, array $data = [])
 * @method static HttpResponse put(string $url, array $data = [])
 * @method static HttpResponse patch(string $url, array $data = [])
 * @method static HttpResponse delete(string $url, array $data = [])
 */
class Http
{
    protected static bool $faking = false;
    protected static array $fakeResponses = [];
    protected static array $recordedRequests = [];

    protected array $headers = ['Accept' => 'application/json'];
    protected int $timeout = 10;
    protected string $baseUrl = '';
    protected int $retryTimes = 1;
    protected int $retrySleepMs = 100;

    public static function fake(array|callable|HttpResponse $fakes = []): void
    {
        static::$faking = true;
        static::$fakeResponses = is_array($fakes) ? $fakes : ['*' => $fakes];
        static::$recordedRequests = [];
    }

    public static function isFaking(): bool
    {
        return static::$faking;
    }

    public static function resetFakes(): void
    {
        static::$faking = false;
        static::$fakeResponses = [];
        static::$recordedRequests = [];
    }

    public static function getRecordedRequests(): array
    {
        return static::$recordedRequests;
    }

    public function __call(string $method, array $args): mixed
    {
        return match ($method) {
            'withHeaders'   => $this->applyHeaders($args[0] ?? []),
            'withToken'     => $this->applyHeaders(['Authorization' => trim(($args[1] ?? 'Bearer') . ' ' . ($args[0] ?? ''))]),
            'withRequestId' => $this->applyRequestId($args[0] ?? null),
            'timeout'       => $this->applyTimeout((int)($args[0] ?? 10)),
            'retry'         => $this->applyRetry((int)($args[0] ?? 3), (int)($args[1] ?? 100)),
            'baseUrl'       => $this->applyBaseUrl((string)($args[0] ?? '')),
            'get'           => $this->send('GET', (string)($args[0] ?? ''), ['query' => $args[1] ?? []]),
            'post'          => $this->send('POST', (string)($args[0] ?? ''), ['json' => $args[1] ?? []]),
            'put'           => $this->send('PUT', (string)($args[0] ?? ''), ['json' => $args[1] ?? []]),
            'patch'         => $this->send('PATCH', (string)($args[0] ?? ''), ['json' => $args[1] ?? []]),
            'delete'        => $this->send('DELETE', (string)($args[0] ?? ''), ['json' => $args[1] ?? []]),
            default         => throw new \BadMethodCallException("Method Http::{$method}() does not exist."),
        };
    }

    public static function __callStatic(string $method, array $args): mixed
    {
        return (new static())->__call($method, $args);
    }

    protected function applyHeaders(array $headers): static
    {
        $this->headers = array_merge($this->headers, $headers);
        return $this;
    }

    protected function applyRequestId(?string $requestId = null): static
    {
        $id = $requestId
            ?? (class_exists(\App\Middleware\RequestIdMiddleware::class)
                ? \App\Middleware\RequestIdMiddleware::getId()
                : null)
            ?? Str::uuid();
        $this->headers['X-Request-ID'] = $id;
        return $this;
    }

    protected function applyTimeout(int $seconds): static
    {
        $this->timeout = max(1, $seconds);
        return $this;
    }

    protected function applyRetry(int $times, int $sleepMs = 100): static
    {
        $this->retryTimes = max(1, $times);
        $this->retrySleepMs = max(0, $sleepMs);
        return $this;
    }

    /**
     * Execute multiple HTTP requests concurrently via curl_multi (or fake pool in tests).
     *
     * Usage:
     *   $responses = Http::pool([
     *       'users'  => ['method' => 'GET', 'url' => 'https://svc-a/users'],
     *       'orders' => ['method' => 'GET', 'url' => 'https://svc-b/orders'],
     *   ]);
     *
     * @return array<string|int, HttpResponse>
     */
    public static function pool(array $requests): array
    {
        if (static::$faking || !function_exists('curl_multi_init')) {
            $results = [];
            foreach ($requests as $key => $spec) {
                $method = strtoupper((string)($spec['method'] ?? 'GET'));
                $url = (string)($spec['url'] ?? '');
                $client = new static();
                if (!empty($spec['headers'])) {
                    $client->applyHeaders($spec['headers']);
                }
                $results[$key] = $client->send($method, $url, [
                    'query' => $spec['query'] ?? [],
                    'json'  => $spec['json'] ?? null,
                ]);
            }
            return $results;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($requests as $key => $spec) {
            $ch = curl_init();
            $method = strtoupper((string)($spec['method'] ?? 'GET'));
            $url = (string)($spec['url'] ?? '');
            if (!empty($spec['query'])) {
                $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($spec['query']);
            }
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, (int)($spec['timeout'] ?? 10));
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

            $hdrs = ['Accept: application/json'];
            foreach ($spec['headers'] ?? [] as $hk => $hv) {
                $hdrs[] = "{$hk}: {$hv}";
            }
            if (isset($spec['json'])) {
                $body = (string)json_encode($spec['json']);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                $hdrs[] = 'Content-Type: application/json';
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrs);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
        }

        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.05);
            }
        } while ($running > 0);

        $results = [];
        foreach ($handles as $key => $ch) {
            $body = (string)curl_multi_getcontent($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $results[$key] = new HttpResponse($status ?: 503, $body);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $results;
    }

    protected function applyBaseUrl(string $baseUrl): static
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        return $this;
    }

    public function send(string $method, string $url, array $options = []): HttpResponse
    {
        if ($this->baseUrl !== '' && !str_starts_with($url, 'http://') && !str_starts_with($url, 'https://')) {
            $url = $this->baseUrl . '/' . ltrim($url, '/');
        }

        $query = $options['query'] ?? [];
        if (!empty($query)) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        // Automatically propagate X-Request-ID for distributed tracing if active
        if (!isset($this->headers['X-Request-ID']) && class_exists(\App\Middleware\RequestIdMiddleware::class)) {
            $activeId = \App\Middleware\RequestIdMiddleware::getId();
            if ($activeId) {
                $this->headers['X-Request-ID'] = $activeId;
            }
        }

        $payload = $options['json'] ?? null;
        $attempt = 0;
        $response = null;

        while ($attempt < $this->retryTimes) {
            $attempt++;
            static::$recordedRequests[] = [
                'method'  => strtoupper($method),
                'url'     => $url,
                'headers' => $this->headers,
                'timeout' => $this->timeout,
                'payload' => $payload,
                'attempt' => $attempt,
            ];

            $response = static::$faking
                ? $this->resolveFakeResponse($url, $method, $payload)
                : $this->executeCurl($method, $url, $payload);

            if ($response->successful() || $response->status() < 500) {
                return $response;
            }

            if ($attempt < $this->retryTimes && $this->retrySleepMs > 0) {
                usleep($this->retrySleepMs * 1000 * $attempt);
            }
        }

        return $response ?? new HttpResponse(503, '');
    }

    protected function resolveFakeResponse(string $url, string $method, mixed $payload): HttpResponse
    {
        foreach (static::$fakeResponses as $pattern => $fake) {
            $cleanPattern = str_replace('*', '', (string)$pattern);
            $isMatch = ($pattern === '*') || fnmatch((string)$pattern, $url) || ($cleanPattern !== '' && str_contains($url, $cleanPattern));
            if ($isMatch) {
                if ($fake instanceof HttpResponse) {
                    return $fake;
                }
                if (is_callable($fake)) {
                    $result = $fake($url, $method, $payload);
                    return $result instanceof HttpResponse ? $result : new HttpResponse(200, (string)json_encode($result));
                }
                if (is_array($fake)) {
                    return new HttpResponse(200, (string)json_encode($fake));
                }
                return new HttpResponse(200, (string)$fake);
            }
        }

        return new HttpResponse(200, (string)json_encode(['message' => 'Faked default response']));
    }

    protected function executeCurl(string $method, string $url, mixed $payload): HttpResponse
    {
        if (!function_exists('curl_init')) {
            return new HttpResponse(500, (string)json_encode(['error' => 'cURL extension is not enabled']));
        }

        $ch = curl_init();
        $responseHeaders = [];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($curl, $header) use (&$responseHeaders) {
            $len = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $responseHeaders[trim($parts[0])] = trim($parts[1]);
            }
            return $len;
        });

        $formattedHeaders = [];
        foreach ($this->headers as $key => $val) {
            $formattedHeaders[] = "{$key}: {$val}";
        }

        if ($payload !== null) {
            $jsonString = (string) json_encode($payload);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonString);
            $formattedHeaders[] = 'Content-Type: application/json';
            $formattedHeaders[] = 'Content-Length: ' . strlen($jsonString);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $formattedHeaders);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return new HttpResponse(503, (string)json_encode(['error' => $error ?: 'HTTP request failed']), $responseHeaders);
        }

        return new HttpResponse($status ?: 200, (string)$body, $responseHeaders);
    }
}
