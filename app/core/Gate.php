<?php

namespace App\Core;

use App\Core\Exceptions\AuthorizationException;

class Gate
{
    protected static array $abilities = [];
    protected static array $policies = [];
    protected mixed $userOverride = null;
    protected bool $hasUserOverride = false;

    public function __construct(mixed $user = null, bool $hasUserOverride = false)
    {
        $this->userOverride = $user;
        $this->hasUserOverride = $hasUserOverride;
    }

    /**
     * Create Gate instance bound to a specific user.
     */
    public static function forUser(mixed $user): static
    {
        return new static($user, true);
    }

    public static function define(string $ability, callable $callback): void
    {
        static::$abilities[$ability] = $callback;
    }

    public static function policy(string $modelClass, string $policyClass): void
    {
        static::$policies[$modelClass] = $policyClass;
    }

    public static function reset(): void
    {
        static::$abilities = [];
        static::$policies = [];
    }

    /**
     * Check if user is allowed to perform an ability.
     *
     * Supports both:
     * - Laravel-style: `gate()->allows('edit-product', $product)` / `Gate::forUser($u)->allows('edit-product', $product)`
     * - Explicit-user style: `Gate::allows('edit-product', $user, $product)` (3 args)
     */
    public function allows(string $ability, mixed $arg1 = null, mixed $arg2 = null): bool
    {
        if (func_num_args() >= 3) {
            $user = $arg1 ?? ($this->hasUserOverride ? $this->userOverride : Auth::user());
            $params = $arg2;
        } else {
            $user = $this->hasUserOverride ? $this->userOverride : Auth::user();
            $params = $arg1;
        }

        if (isset(static::$abilities[$ability])) {
            return (bool) call_user_func(static::$abilities[$ability], $user, $params);
        }

        $targetClass = is_object($params) ? get_class($params) : (is_string($params) ? $params : null);
        if ($targetClass && isset(static::$policies[$targetClass])) {
            $policyClass = static::$policies[$targetClass];
            $policy = new $policyClass();

            if (method_exists($policy, 'before')) {
                $before = $policy->before($user, $ability, $params);
                if (!is_null($before)) {
                    return (bool) $before;
                }
            }

            if (method_exists($policy, $ability)) {
                return (bool) $policy->$ability($user, $params);
            }
        }

        return false;
    }

    public function denies(string $ability, mixed $arg1 = null, mixed $arg2 = null): bool
    {
        if (func_num_args() >= 3) {
            return !$this->allows($ability, $arg1, $arg2);
        }
        return !$this->allows($ability, $arg1);
    }

    /**
     * Authorize action or throw HTTP 403 AuthorizationException.
     */
    public function authorize(string $ability, mixed $arg1 = null, mixed $arg2 = null): bool
    {
        $denied = func_num_args() >= 3
            ? $this->denies($ability, $arg1, $arg2)
            : $this->denies($ability, $arg1);

        if ($denied) {
            throw new AuthorizationException("This action is unauthorized. Access denied for ability: {$ability}");
        }
        return true;
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        return (new static())->$method(...$arguments);
    }
}
