<?php

namespace App\Core;

/**
 * Hardened Session Manager (HttpOnly, SameSite=Lax, Strict Mode, Auto-HTTPS Secure, Redis-Ready).
 */
class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $sameSite = getenv('SESSION_SAME_SITE') ?: 'Lax';
        $lifetime = (int)(getenv('SESSION_LIFETIME') ?: 120) * 60;

        // Multi-container Redis session support (`SESSION_DRIVER=redis`)
        $driver = strtolower((string)(getenv('SESSION_DRIVER') ?: 'file'));
        if ($driver === 'redis' && extension_loaded('redis')) {
            $host = getenv('REDIS_HOST') ?: '127.0.0.1';
            $port = getenv('REDIS_PORT') ?: '6379';
            $pass = getenv('REDIS_PASSWORD') ?: '';
            $savePath = "tcp://{$host}:{$port}" . ($pass !== '' ? "?auth={$pass}" : '');
            @ini_set('session.save_handler', 'redis');
            @ini_set('session.save_path', $savePath);
        }

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');

        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => $sameSite,
        ]);

        session_start();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, $_SESSION ?? []);
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function flush(): void
    {
        $_SESSION = [];
    }

    public static function regenerate(bool $deleteOld = true): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id($deleteOld);
        }
    }
}
