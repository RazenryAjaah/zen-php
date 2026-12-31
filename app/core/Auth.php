<?php

namespace App\Core;

class Auth
{
    protected static string $defaultGuard = 'web';
    protected static array $activeUsers = [];

    protected string $selectedGuard;

    public function __construct(?string $guard = null)
    {
        $this->selectedGuard = $guard ?? static::$defaultGuard;
    }

    /**
     * Return a guard-scoped Auth instance without mutating the global default guard.
     */
    public static function guard(?string $name = null): static
    {
        return new static($name ?? static::$defaultGuard);
    }

    public static function reset(): void
    {
        static::$defaultGuard = 'web';
        static::$activeUsers = [];
    }

    public function guardName(): string
    {
        return $this->selectedGuard;
    }

    protected function resolveGuard(?string $guard = null): string
    {
        return $guard ?? $this->selectedGuard ?? static::$defaultGuard;
    }

    /**
     * Check if current or given guard is authenticated.
     */
    public function checkGuard(?string $guard = null): bool
    {
        return $this->userForGuard($guard) !== null;
    }

    public function guestGuard(?string $guard = null): bool
    {
        return !$this->checkGuard($guard);
    }

    public function userForGuard(?string $guard = null): mixed
    {
        $target = $this->resolveGuard($guard);

        if (isset(static::$activeUsers[$target])) {
            return static::$activeUsers[$target];
        }

        if ($target === 'api') {
            $token = Request::capture()->bearerToken() ?: TokenAuth::getBearerToken();
            if ($token) {
                $payload = TokenAuth::verifyToken($token);
                if (is_array($payload) && ($payload['type'] ?? 'access') !== 'refresh') {
                    $userObj = (object) array_merge($payload, [
                        'id' => $payload['sub'] ?? null,
                    ]);
                    static::$activeUsers['api'] = $userObj;
                    return $userObj;
                }
            }
            return null;
        }

        if (isset($_SESSION['user'])) {
            return $_SESSION['user'];
        }

        if (isset($_SESSION['user_id'])) {
            return (object) [
                'id'   => $_SESSION['user_id'],
                'name' => $_SESSION['user_name'] ?? 'User',
            ];
        }

        return null;
    }

    public function idForGuard(?string $guard = null): mixed
    {
        $user = $this->userForGuard($guard);
        if (is_object($user)) {
            return $user->id ?? $user->user_id ?? $user->sub ?? null;
        }
        if (is_array($user)) {
            return $user['id'] ?? $user['user_id'] ?? $user['sub'] ?? null;
        }
        return null;
    }

    public function setUserForGuard(mixed $user, ?string $guard = null): void
    {
        $target = $this->resolveGuard($guard);
        static::$activeUsers[$target] = $user;

        if ($target === 'web' && is_object($user)) {
            $_SESSION['user_id'] = $user->id ?? null;
            $_SESSION['user_name'] = $user->name ?? 'User';
        }
    }

    public function loginForGuard(mixed $id, string $name = '', ?string $guard = null): void
    {
        $target = $this->resolveGuard($guard);

        if ($target === 'web' && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }

        if ($target === 'web') {
            $_SESSION['user_id'] = $id;
            $_SESSION['user_name'] = $name;
        }

        static::$activeUsers[$target] = (object) ['id' => $id, 'name' => $name];
    }

    public function logoutForGuard(?string $guard = null): void
    {
        $target = $this->resolveGuard($guard);
        unset(static::$activeUsers[$target]);

        if ($target === 'web' && session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user']);
            if (!headers_sent()) {
                @session_regenerate_id(true);
            }
        }
    }

    /**
     * Support both static (`Auth::user('api')`) and instance (`auth('api')->user()`) calls cleanly.
     */
    public function __call(string $method, array $arguments): mixed
    {
        return match ($method) {
            'check'   => $this->checkGuard(...$arguments),
            'guest'   => $this->guestGuard(...$arguments),
            'user'    => $this->userForGuard(...$arguments),
            'id'      => $this->idForGuard(...$arguments),
            'setUser' => $this->setUserForGuard(...$arguments),
            'login'   => $this->loginForGuard(...$arguments),
            'logout'  => $this->logoutForGuard(...$arguments),
            default   => throw new \BadMethodCallException("Method Auth::{$method}() does not exist."),
        };
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        return (new static())->__call($method, $arguments);
    }
}
