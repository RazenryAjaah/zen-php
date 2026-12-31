<?php

namespace App\Core;

/**
 * Zen PHP Ultra-Light IoC Container & Recursive Auto-Wiring Engine
 *
 * Features:
 *  - Automatic recursive constructor dependency injection (zero configuration!)
 *  - Interface-to-implementation bindings (`bind`), shared instances (`singleton`, `instance`)
 *  - Method & Closure dependency injection (`call`) alongside route parameters
 *  - Reflection caching for near-zero runtime overhead
 *  - Circular dependency detection with clear error messages
 */
class Container
{
    protected static ?self $instance = null;

    /** @var array<string, array{concrete: callable|string, shared: bool}> */
    protected array $bindings = [];

    /** @var array<string, mixed> */
    protected array $instances = [];

    /** @var array<string, string> */
    protected array $aliases = [];

    /** @var array<string, bool> */
    protected array $buildStack = [];

    /** @var array<string, \ReflectionClass> */
    protected array $reflectionCache = [];

    public static function getInstance(): self
    {
        if (static::$instance === null) {
            static::$instance = new static();
            static::$instance->instance(self::class, static::$instance);
        }
        return static::$instance;
    }

    public static function reset(): void
    {
        static::$instance = null;
    }

    /**
     * Bind an abstract class/interface to a concrete class name or factory Closure.
     */
    public function bind(string $abstract, callable|string|null $concrete = null, bool $shared = false): void
    {
        unset($this->instances[$abstract]);
        $this->bindings[$abstract] = [
            'concrete' => $concrete ?? $abstract,
            'shared'   => $shared,
        ];
    }

    /**
     * Bind a shared singleton service (resolved once and reused).
     */
    public function singleton(string $abstract, callable|string|null $concrete = null): void
    {
        $this->bind($abstract, $concrete, true);
    }

    /**
     * Register an already-instantiated object as a shared instance.
     */
    public function instance(string $abstract, mixed $instance): mixed
    {
        $this->instances[$abstract] = $instance;
        return $instance;
    }

    /**
     * Register a short alias pointing to an abstract key.
     */
    public function alias(string $abstract, string $alias): void
    {
        $this->aliases[$alias] = $abstract;
    }

    public function bound(string $abstract): bool
    {
        $abstract = $this->resolveAlias($abstract);
        return isset($this->bindings[$abstract]) || isset($this->instances[$abstract]);
    }

    public function getBindings(): array
    {
        return array_keys($this->bindings);
    }

    protected function resolveAlias(string $abstract): string
    {
        while (isset($this->aliases[$abstract])) {
            $abstract = $this->aliases[$abstract];
        }
        return $abstract;
    }

    /**
     * Resolve a class/interface with full recursive constructor auto-wiring.
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        $abstract = $this->resolveAlias($abstract);

        // Return cached singleton/instance when no custom override parameters are passed
        if (empty($parameters) && array_key_exists($abstract, $this->instances)) {
            return $this->instances[$abstract];
        }

        $concrete = $this->bindings[$abstract]['concrete'] ?? $abstract;
        $isShared = $this->bindings[$abstract]['shared'] ?? false;

        if ($concrete instanceof \Closure || (is_callable($concrete) && !is_string($concrete))) {
            $object = $concrete($this, $parameters);
        } else {
            $object = $this->build((string)$concrete, $parameters);
        }

        if ($isShared && empty($parameters)) {
            $this->instances[$abstract] = $object;
        }

        return $object;
    }

    /**
     * Auto-wire and instantiate a concrete class via Reflection.
     */
    protected function build(string $concrete, array $parameters = []): object
    {
        if (isset($this->buildStack[$concrete])) {
            $chain = implode(' -> ', array_keys($this->buildStack)) . ' -> ' . $concrete;
            throw new \RuntimeException("Circular dependency detected while auto-wiring: {$chain}");
        }

        if (!class_exists($concrete)) {
            if (interface_exists($concrete)) {
                throw new \RuntimeException(
                    "Interface [{$concrete}] is not bound in Container. Bind it via app()->bind({$concrete}::class, YourImpl::class)."
                );
            }
            throw new \RuntimeException("Target class [{$concrete}] does not exist.");
        }

        $reflector = $this->reflectionCache[$concrete] ??= new \ReflectionClass($concrete);

        if (!$reflector->isInstantiable()) {
            throw new \RuntimeException("Target [{$concrete}] is not instantiable.");
        }

        $constructor = $reflector->getConstructor();
        if ($constructor === null || $constructor->getNumberOfParameters() === 0) {
            return $reflector->newInstance();
        }

        $this->buildStack[$concrete] = true;
        try {
            $args = $this->resolveDependencies($constructor->getParameters(), $parameters);
            return $reflector->newInstanceArgs($args);
        } finally {
            unset($this->buildStack[$concrete]);
        }
    }

    /**
     * Invoke a callable (`[ClassName, 'method']`, `[$obj, 'method']`, or Closure)
     * with automatic dependency injection + positional/named route parameters!
     */
    public function call(callable|array $callback, array $parameters = []): mixed
    {
        if (is_array($callback)) {
            [$target, $method] = $callback;
            if (is_string($target)) {
                $target = $this->make($target);
            }
            $ref = new \ReflectionMethod($target, $method);
            $args = $this->resolveDependencies($ref->getParameters(), $parameters);
            return $ref->invokeArgs($target, $args);
        }

        $ref = new \ReflectionFunction($callback);
        $args = $this->resolveDependencies($ref->getParameters(), $parameters);
        return $ref->invokeArgs($args);
    }

    /**
     * Resolve ReflectionParameter list using explicit overrides, auto-wired services, positional args, or defaults.
     *
     * @param \ReflectionParameter[] $reflectionParams
     */
    protected function resolveDependencies(array $reflectionParams, array $parameters = []): array
    {
        $resolved = [];
        // Extract purely positional values (e.g., regex route matches like [$id, $slug])
        $positional = [];
        foreach ($parameters as $k => $v) {
            if (is_int($k)) {
                $positional[] = $v;
            }
        }
        $posIdx = 0;

        foreach ($reflectionParams as $param) {
            $name = $param->getName();

            // 1. Explicit named parameter override (skip scalar route params when param is a Model -> handled by Route Model Binding!)
            $type = $param->getType();
            $isModelBinding = $type instanceof \ReflectionNamedType
                && !$type->isBuiltin()
                && class_exists($type->getName())
                && is_subclass_of($type->getName(), Model::class);

            if (array_key_exists($name, $parameters) && (!$isModelBinding || is_object($parameters[$name]))) {
                $resolved[] = $parameters[$name];
                continue;
            }

            // 2. Class / Interface typehint -> Auto-wire from Container (with FormRequest & Route Model Binding!)
            $type = $param->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();

                // Check if caller explicitly supplied an instance of this type in $parameters
                $matchedParam = false;
                foreach ($parameters as $val) {
                    if (is_object($val) && ($val instanceof $typeName)) {
                        $resolved[] = $val;
                        $matchedParam = true;
                        break;
                    }
                }
                if ($matchedParam) {
                    continue;
                }

                // FormRequest auto-authorization & auto-validation!
                if (class_exists($typeName) && is_subclass_of($typeName, FormRequest::class)) {
                    $baseReq = $this->bound(Request::class) ? $this->make(Request::class) : Request::capture();
                    $resolved[] = $typeName::createFromRequest($baseReq);
                    continue;
                }

                // Implicit Route Model Binding (e.g. Route::get('/products/{product}', fn(Product $product) => ...))
                if (class_exists($typeName) && is_subclass_of($typeName, Model::class)) {
                    $routeVal = null;
                    if (array_key_exists($name, $parameters) && !is_object($parameters[$name])) {
                        $routeVal = $parameters[$name];
                    } elseif (array_key_exists($posIdx, $positional) && !is_object($positional[$posIdx])) {
                        $routeVal = $positional[$posIdx++];
                    }

                    if ($routeVal !== null) {
                        $model = $typeName::find($routeVal);
                        if ($model === null) {
                            if ($param->allowsNull()) {
                                $resolved[] = null;
                                continue;
                            }
                            $short = (new \ReflectionClass($typeName))->getShortName();
                            throw new \App\Core\Exceptions\HttpException(404, "{$short} [{$routeVal}] not found.");
                        }
                        $resolved[] = $model;
                        continue;
                    }
                }

                // Auto-wire from Container (even if nullable & default null, prefer resolving concrete/bound types!)
                if ($this->bound($typeName) || class_exists($typeName)) {
                    $resolved[] = $this->make($typeName);
                    continue;
                }

                if ($param->isDefaultValueAvailable()) {
                    $resolved[] = $param->getDefaultValue();
                    continue;
                }

                if ($param->allowsNull()) {
                    $resolved[] = null;
                    continue;
                }

                // Trigger helpful unbound interface error
                $resolved[] = $this->make($typeName);
                continue;
            }

            // 3. Positional parameter (e.g., route regex capture like `{id}`)
            if (array_key_exists($posIdx, $positional)) {
                $val = $positional[$posIdx++];
                if ($type instanceof \ReflectionNamedType && $type->isBuiltin()) {
                    $val = match ($type->getName()) {
                        'int'   => (int) $val,
                        'float' => (float) $val,
                        'bool'  => filter_var($val, FILTER_VALIDATE_BOOLEAN),
                        'string'=> (string) $val,
                        default => $val,
                    };
                }
                $resolved[] = $val;
                continue;
            }

            // 4. Default parameter value or nullable fallback
            if ($param->isDefaultValueAvailable()) {
                $resolved[] = $param->getDefaultValue();
                continue;
            }

            if ($param->allowsNull()) {
                $resolved[] = null;
                continue;
            }

            throw new \RuntimeException(
                "Unresolvable primitive dependency [\${$name}] in " .
                ($param->getDeclaringClass()?->getName() ?? 'Closure') . '::' . $param->getDeclaringFunction()->getName()
            );
        }

        return $resolved;
    }
}
