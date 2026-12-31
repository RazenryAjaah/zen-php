<?php

namespace App\Core;

/**
 * Secure Cookie Jar with Optional AES-256-GCM Encryption & Hardened Defaults.
 */
class Cookie
{
    public static function set(
        string $name,
        string $value,
        int $minutes = 60,
        bool $encrypt = true,
        string $path = '/',
        string $domain = '',
        ?bool $secure = null,
        bool $httpOnly = true,
        string $sameSite = 'Lax'
    ): bool {
        $stored = $encrypt ? Crypt::encrypt($value) : $value;
        $isHttps = $secure ?? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'));
        $expires = $minutes > 0 ? time() + ($minutes * 60) : 0;

        $_COOKIE[$name] = $stored;

        if (headers_sent() || Response::isTesting()) {
            return true;
        }

        return setcookie($name, $stored, [
            'expires'  => $expires,
            'path'     => $path,
            'domain'   => $domain,
            'secure'   => $isHttps,
            'httponly' => $httpOnly,
            'samesite' => $sameSite,
        ]);
    }

    public static function get(string $name, mixed $default = null, bool $encrypted = true): mixed
    {
        if (!isset($_COOKIE[$name])) {
            return $default;
        }
        $raw = (string)$_COOKIE[$name];
        if (!$encrypted) {
            return $raw;
        }
        try {
            return Crypt::decrypt($raw);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public static function has(string $name): bool
    {
        return isset($_COOKIE[$name]);
    }

    public static function forget(string $name, string $path = '/', string $domain = ''): bool
    {
        unset($_COOKIE[$name]);
        if (headers_sent() || Response::isTesting()) {
            return true;
        }
        return setcookie($name, '', [
            'expires'  => time() - 3600,
            'path'     => $path,
            'domain'   => $domain,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
