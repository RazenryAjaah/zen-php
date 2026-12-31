<?php

namespace App\Core;

class Route
{
    private static array $routes = [];
    private static array $namedRoutes = [];
    private static array $globalMiddleware = [];
    private static ?int $lastRouteIndex = null;
    private static string $groupPrefix = '';
    private static array $groupMiddleware = [];
    private static bool $cacheLoaded = false;

    public static function get(string $uri, callable|array $callback): static
    {
        return self::add('GET', $uri, $callback);
    }

    public static function post(string $uri, callable|array $callback): static
    {
        return self::add('POST', $uri, $callback);
    }

    public static function put(string $uri, callable|array $callback): static
    {
        return self::add('PUT', $uri, $callback);
    }

    public static function delete(string $uri, callable|array $callback): static
    {
        return self::add('DELETE', $uri, $callback);
    }

    public static function patch(string $uri, callable|array $callback): static
    {
        return self::add('PATCH', $uri, $callback);
    }

    public static function options(string $uri, callable|array $callback): static
    {
        return self::add('OPTIONS', $uri, $callback);
    }

    public static function any(string $uri, callable|array $callback): static
    {
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            self::add($method, $uri, $callback);
        }
        return new static();
    }

    /**
     * Register global middleware that runs on every matched request.
     */
    public static function use(string|callable $middleware): void
    {
        if (!in_array($middleware, self::$globalMiddleware, true)) {
            self::$globalMiddleware[] = $middleware;
        }
    }

    private static array $middlewareAliases = [
        'auth'       => \App\Middleware\AuthMiddleware::class,
        'cors'       => \App\Middleware\CorsMiddleware::class,
        'csrf'       => \App\Middleware\CsrfMiddleware::class,
        'json'       => \App\Middleware\ForceJsonMiddleware::class,
        'throttle'   => \App\Middleware\RateLimitMiddleware::class,
        'role'       => \App\Middleware\AbilityMiddleware::class,
        'ability'    => \App\Middleware\AbilityMiddleware::class,
        'apikey'     => \App\Middleware\ApiKeyMiddleware::class,
        'idempotent' => \App\Middleware\IdempotencyMiddleware::class,
        'etag'       => \App\Middleware\ETagMiddleware::class,
        'accesslog'  => \App\Middleware\ApiAccessLogMiddleware::class,
    ];

    /**
     * Register a short middleware alias (e.g. `Route::aliasMiddleware('throttle', RateLimitMiddleware::class)`).
     */
    public static function aliasMiddleware(string $alias, string $class): void
    {
        self::$middlewareAliases[strtolower(trim($alias))] = $class;
    }

    /**
     * Ergonomic API version route group with automatic ForceJson, CORS, and X-API-Version header.
     */
    public static function apiVersion(string $version, callable $callback, array $middleware = []): void
    {
        $ver = trim($version, '/');
        $versionHeader = static function (Request $req, callable $next) use ($ver): mixed {
            $res = $next($req);
            if ($res instanceof Response) {
                $res->header('X-API-Version', $ver);
            } elseif (!headers_sent()) {
                header('X-API-Version: ' . $ver);
            }
            return $res;
        };

        $stack = array_merge([
            \App\Middleware\ForceJsonMiddleware::class,
            \App\Middleware\CorsMiddleware::class,
            $versionHeader,
        ], $middleware);

        self::group(['prefix' => '/api/' . $ver, 'middleware' => $stack], $callback);
    }

    /**
     * Route Grouping (prefix & middleware)
     */
    public static function group(array $attributes, callable $callback): void
    {
        $previousPrefix = self::$groupPrefix;
        $previousMiddleware = self::$groupMiddleware;

        if (isset($attributes['prefix'])) {
            self::$groupPrefix = rtrim($previousPrefix, '/') . '/' . trim((string)$attributes['prefix'], '/');
        }

        if (isset($attributes['middleware'])) {
            $middlewares = is_array($attributes['middleware']) ? $attributes['middleware'] : [$attributes['middleware']];
            self::$groupMiddleware = array_merge($previousMiddleware, $middlewares);
        }

        call_user_func($callback);

        self::$groupPrefix = $previousPrefix;
        self::$groupMiddleware = $previousMiddleware;
    }

    private static function add(string $method, string $uri, callable|array $callback): static
    {
        $fullUri = '/' . trim(self::$groupPrefix . '/' . trim($uri, '/'), '/');
        if ($fullUri === '') {
            $fullUri = '/';
        }

        $originalUri = $fullUri;
        preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $fullUri, $paramNames);
        $regexUri = preg_replace('/\{[a-zA-Z0-9_]+\}/', '([a-zA-Z0-9_\-]+)', $fullUri);

        self::$routes[] = [
            'method'       => strtoupper($method),
            'uri'          => '#^' . $regexUri . '$#',
            'original_uri' => $originalUri,
            'params'       => $paramNames[1] ?? [],
            'callback'     => $callback,
            'middleware'   => self::$groupMiddleware,
            'name'         => null,
        ];

        self::$lastRouteIndex = count(self::$routes) - 1;
        return new static();
    }

    public function name(string $name): static
    {
        if (self::$lastRouteIndex !== null && isset(self::$routes[self::$lastRouteIndex])) {
            self::$routes[self::$lastRouteIndex]['name'] = $name;
            self::$namedRoutes[$name] = self::$routes[self::$lastRouteIndex]['original_uri'];
        }
        return $this;
    }

    public function middleware(string|array|callable $middleware): static
    {
        if (self::$lastRouteIndex !== null && isset(self::$routes[self::$lastRouteIndex])) {
            $items = is_array($middleware) ? $middleware : [$middleware];
            self::$routes[self::$lastRouteIndex]['middleware'] = array_merge(
                self::$routes[self::$lastRouteIndex]['middleware'],
                $items
            );
        }
        return $this;
    }

    public static function all(): array
    {
        return self::$routes;
    }

    public static function namedRoutes(): array
    {
        self::loadCacheIfAvailable();
        return self::$namedRoutes;
    }

    public static function reset(): void
    {
        self::$routes = [];
        self::$namedRoutes = [];
        self::$globalMiddleware = [];
        self::$lastRouteIndex = null;
        self::$groupPrefix = '';
        self::$groupMiddleware = [];
        self::$cacheLoaded = false;
    }

    public static function getUrl(string $name, array $params = []): string
    {
        self::loadCacheIfAvailable();

        if (!isset(self::$namedRoutes[$name])) {
            if ($name === 'docs.index' && isset(self::$namedRoutes['docs'])) {
                $name = 'docs';
            } elseif ($name === 'docs' && isset(self::$namedRoutes['docs.index'])) {
                $name = 'docs.index';
            } else {
                return baseUrl(ltrim($name, '/'));
            }
        }

        $uri = self::$namedRoutes[$name];
        foreach ($params as $key => $value) {
            $uri = str_replace('{' . $key . '}', rawurlencode((string)$value), $uri);
        }

        return baseUrl($uri);
    }

    /**
     * Execute a full Onion Middleware Pipeline (`handle(Request $req, callable $next)`)
     * while remaining 100% backward-compatible with legacy before-only `handle()` / `handle(Request $req)`.
     */
    protected static function runPipeline(array $middlewares, Request $request, callable $destination): mixed
    {
        $container = Container::getInstance();
        $container->instance(Request::class, $request);

        $pipeline = array_reduce(
            array_reverse($middlewares),
            function (callable $next, string|callable $middleware) use ($container): callable {
                return function (Request $req) use ($middleware, $next, $container): mixed {
                    $container->instance(Request::class, $req);

                    // Closure middleware: supports fn($req, $next) OR fn($req)
                    if (is_callable($middleware) && !is_string($middleware)) {
                        $ref = new \ReflectionFunction($middleware);
                        if ($ref->getNumberOfParameters() >= 2) {
                            return $middleware($req, $next);
                        }
                        $middleware($req);
                        return $next($req);
                    }

                    $mwClass = $middleware;
                    $mwArgs = [];
                    $mwAlias = null;
                    if (is_string($middleware)) {
                        if (str_contains($middleware, ':')) {
                            [$mwName, $argStr] = explode(':', $middleware, 2);
                            $mwAlias = strtolower(trim($mwName));
                            $mwClass = self::$middlewareAliases[$mwAlias] ?? $mwName;
                            $mwArgs = array_values(array_map('trim', explode(',', $argStr)));
                        } else {
                            $lower = strtolower(trim($middleware));
                            if (isset(self::$middlewareAliases[$lower])) {
                                $mwAlias = $lower;
                                $mwClass = self::$middlewareAliases[$lower];
                            }
                        }
                    }

                    if (is_string($mwClass) && class_exists($mwClass) && method_exists($mwClass, 'handle')) {
                        $ref = new \ReflectionMethod($mwClass, 'handle');
                        $params = $ref->getParameters();

                        // Detect Onion middleware: 2nd param is callable (`$next`) or named `next`
                        $isOnion = false;
                        if (isset($params[1])) {
                            $t = $params[1]->getType();
                            $isOnion = ($params[1]->getName() === 'next')
                                || ($t instanceof \ReflectionNamedType && in_array($t->getName(), ['callable', \Closure::class], true));
                        }

                        // Prefix mode name for role:... vs ability:... when sharing AbilityMiddleware
                        if ($mwAlias === 'role' && !empty($mwArgs)) {
                            array_unshift($mwArgs, 'role');
                        } elseif ($mwAlias === 'ability' && !empty($mwArgs)) {
                            array_unshift($mwArgs, 'ability');
                        }

                        if ($ref->isStatic()) {
                            if ($isOnion) {
                                return $mwClass::handle($req, $next, ...$mwArgs);
                            }
                            if (!empty($params)) {
                                $firstType = $params[0]->getType();
                                if ($firstType instanceof \ReflectionNamedType && ($firstType->getName() === Request::class || is_subclass_of($firstType->getName(), Request::class))) {
                                    $mwClass::handle($req, ...$mwArgs);
                                    return $next($req);
                                }
                            }
                            $mwClass::handle(...$mwArgs);
                            return $next($req);
                        }

                        $instance = $container->make($mwClass);
                        if ($isOnion) {
                            return $instance->handle($req, $next, ...$mwArgs);
                        }
                        if (!empty($mwArgs)) {
                            $instance->handle($req, ...$mwArgs);
                            return $next($req);
                        }
                        $container->call([$instance, 'handle'], ['request' => $req]);
                        return $next($req);
                    }

                    return $next($req);
                };
            },
            $destination
        );

        return $pipeline($request);
    }

    public static function resolve(?Request $customRequest = null): mixed
    {
        $request = $customRequest ?? Request::capture();
        Request::setInstance($request);

        $uri = $request->path();
        $method = $request->method();

        // Handle CORS OPTIONS preflight if any route matches the URI (regardless of method)
        if ($method === 'OPTIONS') {
            foreach (self::$routes as $route) {
                if (preg_match($route['uri'], $uri)) {
                    $allMw = array_merge(self::$globalMiddleware, $route['middleware']);
                    return self::runPipeline($allMw, $request, function (Request $req) use ($route) {
                        if ($route['method'] === 'OPTIONS') {
                            return self::invokeCallback($route, [], $req);
                        }
                        return Response::make('', 204)->send();
                    });
                }
            }
        }

        $pathMatchedOtherMethods = [];

        foreach (self::$routes as $route) {
            if (!preg_match($route['uri'], $uri, $matches)) {
                continue;
            }

            if ($route['method'] !== $method) {
                $pathMatchedOtherMethods[] = $route['method'];
                continue;
            }

            array_shift($matches); // Remove full regex match

            // Bind named route params onto Request
            $namedParams = [];
            foreach ($route['params'] as $idx => $paramName) {
                if (isset($matches[$idx])) {
                    $namedParams[$paramName] = $matches[$idx];
                }
            }
            $request->setRouteParams($namedParams);

            // Execute global + route middlewares as a unified Onion Pipeline!
            $allMw = array_merge(self::$globalMiddleware, $route['middleware']);
            $result = self::runPipeline($allMw, $request, fn(Request $req) => self::invokeCallback($route, $matches, $req));
            if ($result instanceof Response && !$result->isSent()) {
                $result->send();
            }
            return $result;
        }

        // Run global middleware even on 404/405 for consistent RequestId & Security headers
        $fallback = self::runPipeline(self::$globalMiddleware, $request, function (Request $req) use ($pathMatchedOtherMethods, $method, $uri) {
            if (!empty($pathMatchedOtherMethods)) {
                $allow = implode(', ', array_unique($pathMatchedOtherMethods));
                if ($req->wantsJson()) {
                    return Response::apiError(
                        "Method {$method} not allowed. Allowed: {$allow}",
                        405,
                        'METHOD_NOT_ALLOWED',
                        null,
                        ['allowed_methods' => array_values(array_unique($pathMatchedOtherMethods))],
                        ['Allow' => $allow]
                    );
                }
                throw new \App\Core\Exceptions\HttpException(405, "Method {$method} not allowed.", ['Allow' => $allow]);
            }

            if ($req->wantsJson()) {
                return Response::apiError(
                    'API endpoint not found',
                    404,
                    'ENDPOINT_NOT_FOUND',
                    null,
                    ['path' => $uri]
                );
            }

            $error = new \App\Controllers\ErrorController();
            $error->notFound();
            return null;
        });

        if ($fallback instanceof Response && !$fallback->isSent()) {
            $fallback->send();
        }
        return $fallback;
    }

    protected static function invokeCallback(array $route, array $matches, Request $request): mixed
    {
        $container = Container::getInstance();
        $container->instance(Request::class, $request);

        // Merge named route params & positional regex matches so BOTH `$id` and typed Services auto-wire cleanly!
        $params = $matches;
        foreach ($route['params'] ?? [] as $idx => $paramName) {
            if (isset($matches[$idx])) {
                $params[$paramName] = $matches[$idx];
            }
        }

        $callback = $route['callback'];
        if (is_array($callback) || is_callable($callback)) {
            return $container->call($callback, $params);
        }

        return null;
    }

    // --- Route Caching Methods (stored safely outside public/) ---
    public static function getCachePath(): string
    {
        return dirname(__DIR__, 2) . '/storage/framework/routes.cache.php';
    }

    public static function isCached(): bool
    {
        return file_exists(self::getCachePath());
    }

    protected static function loadCacheIfAvailable(): void
    {
        if (self::$cacheLoaded) {
            return;
        }
        self::$cacheLoaded = true;

        $path = self::getCachePath();
        if (file_exists($path)) {
            $cached = @require $path;
            if (is_array($cached) && isset($cached['namedRoutes']) && is_array($cached['namedRoutes'])) {
                self::$namedRoutes = array_merge($cached['namedRoutes'], self::$namedRoutes);
            }
        }
    }

    public static function cache(): bool
    {
        $path = self::getCachePath();
        $dir = dirname($path);
        if (!file_exists($dir)) {
            mkdir($dir, 0775, true);
        }

        $exportData = [
            'namedRoutes' => self::$namedRoutes,
            'routesCount' => count(self::$routes),
            'cachedAt'    => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        $content = "<?php\n\n// Zen PHP Compiled Route Cache\nreturn " . var_export($exportData, true) . ";\n";
        return file_put_contents($path, $content) !== false;
    }

    public static function clearCache(): bool
    {
        self::$cacheLoaded = false;
        $path = self::getCachePath();
        $legacyPath = dirname(__DIR__, 2) . '/public/uploads/temp/routes.cache.php';
        if (file_exists($legacyPath)) {
            @unlink($legacyPath);
        }
        if (file_exists($path)) {
            return @unlink($path);
        }
        return true;
    }
}
