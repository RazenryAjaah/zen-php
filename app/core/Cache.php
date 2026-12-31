<?php

namespace App\Core;

class Cache
{
    protected static array $memoryStore = [];
    protected static ?object $redisClient = null;
    protected static bool $redisAttempted = false;

    protected static function driver(): string
    {
        return strtolower((string)(getenv('CACHE_DRIVER') ?: 'file'));
    }

    protected static function getRedis(): ?object
    {
        if (static::driver() !== 'redis' || !class_exists(\Redis::class)) {
            return null;
        }

        if (static::$redisAttempted) {
            return static::$redisClient;
        }

        static::$redisAttempted = true;
        try {
            $redis = new \Redis();
            $host = getenv('REDIS_HOST') ?: '127.0.0.1';
            $port = (int)(getenv('REDIS_PORT') ?: 6379);
            $redis->connect($host, $port, 1.5);
            $pass = getenv('REDIS_PASSWORD');
            if ($pass !== false && $pass !== '') {
                $redis->auth($pass);
            }
            static::$redisClient = $redis;
        } catch (\Throwable $e) {
            Log::warning('Redis cache unavailable, falling back to file cache', ['error' => $e->getMessage()]);
            static::$redisClient = null;
        }

        return static::$redisClient;
    }

    protected static function getStoragePath(): string
    {
        $dir = dirname(__DIR__, 2) . '/storage/framework/cache';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return $dir;
    }

    protected static function getFilePath(string $key): string
    {
        return static::getStoragePath() . '/' . hash('sha256', $key) . '.json';
    }

    /**
     * Store an item in the cache safely using JSON encoding (no unsafe PHP unserialize).
     */
    public static function put(string $key, mixed $value, int $ttlInSeconds = 3600): bool
    {
        $expiresAt = time() + max(1, $ttlInSeconds);
        $entry = [
            'expires_at' => $expiresAt,
            'value'      => $value,
        ];

        static::$memoryStore[$key] = $entry;

        if ($redis = static::getRedis()) {
            return (bool) $redis->setex('zen_cache:' . $key, max(1, $ttlInSeconds), json_encode($entry));
        }

        $encoded = json_encode($entry, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return false;
        }

        return file_put_contents(static::getFilePath($key), $encoded, LOCK_EX) !== false;
    }

    /**
     * Retrieve an item from the cache.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        if (isset(static::$memoryStore[$key])) {
            if (static::$memoryStore[$key]['expires_at'] >= time()) {
                return static::$memoryStore[$key]['value'];
            }
            unset(static::$memoryStore[$key]);
        }

        if ($redis = static::getRedis()) {
            $raw = $redis->get('zen_cache:' . $key);
            if ($raw === false || $raw === null) {
                return $default;
            }
            $payload = json_decode((string)$raw, true);
            if (!is_array($payload) || !array_key_exists('value', $payload)) {
                return $default;
            }
            static::$memoryStore[$key] = $payload;
            return $payload['value'];
        }

        $filePath = static::getFilePath($key);
        if (!is_file($filePath)) {
            return $default;
        }

        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            return $default;
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload) || !isset($payload['expires_at'])) {
            return $default;
        }

        if (time() > (int)$payload['expires_at']) {
            static::forget($key);
            return $default;
        }

        static::$memoryStore[$key] = $payload;
        return $payload['value'] ?? $default;
    }

    /**
     * Return remaining TTL in seconds for a key (useful for fixed-window rate limiting).
     */
    public static function ttl(string $key): int
    {
        if (isset(static::$memoryStore[$key])) {
            return max(0, (int)static::$memoryStore[$key]['expires_at'] - time());
        }

        if ($redis = static::getRedis()) {
            $ttl = (int)$redis->ttl('zen_cache:' . $key);
            return max(0, $ttl);
        }

        $filePath = static::getFilePath($key);
        if (is_file($filePath)) {
            $payload = json_decode((string)@file_get_contents($filePath), true);
            if (is_array($payload) && isset($payload['expires_at'])) {
                return max(0, (int)$payload['expires_at'] - time());
            }
        }

        return 0;
    }

    public static function has(string $key): bool
    {
        return static::get($key, '__ZEN_CACHE_MISS__') !== '__ZEN_CACHE_MISS__';
    }

    public static function remember(string $key, int $ttlInSeconds, callable $callback): mixed
    {
        $sentinel = '__ZEN_CACHE_MISS__';
        $value = static::get($key, $sentinel);
        if ($value !== $sentinel) {
            return $value;
        }

        $value = call_user_func($callback);
        static::put($key, $value, $ttlInSeconds);
        return $value;
    }

    public static function forget(string $key): bool
    {
        unset(static::$memoryStore[$key]);

        if ($redis = static::getRedis()) {
            $redis->del('zen_cache:' . $key);
            return true;
        }

        $filePath = static::getFilePath($key);
        if (is_file($filePath)) {
            return @unlink($filePath);
        }
        return true;
    }

    public static function flush(): bool
    {
        static::$memoryStore = [];

        if ($redis = static::getRedis()) {
            $keys = $redis->keys('zen_cache:*');
            if (!empty($keys)) {
                $redis->del($keys);
            }
        }

        $dir = static::getStoragePath();
        foreach (array_merge(glob($dir . '/*.json') ?: [], glob($dir . '/*.cache') ?: []) as $file) {
            @unlink($file);
        }
        return true;
    }

    public static function increment(string $key, int $value = 1, int $defaultTtl = 2592000): int
    {
        $existingTtl = static::ttl($key);
        $current = (int) static::get($key, 0);
        $new = $current + $value;
        static::put($key, $new, $existingTtl > 0 ? $existingTtl : $defaultTtl);
        return $new;
    }

    public static function decrement(string $key, int $value = 1): int
    {
        return static::increment($key, -$value);
    }
}
