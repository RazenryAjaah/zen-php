<?php

namespace App\Core;

class Config
{
    protected static array $items = [];
    protected static bool $loaded = false;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (!static::$loaded) {
            static::load();
        }

        // Support dot-notation (e.g. frontend.mode, database.default)
        if (array_key_exists($key, static::$items)) {
            return static::$items[$key];
        }

        if (str_contains($key, '.')) {
            $value = Arr::get(static::$items, $key, '__ZEN_MISSING__');
            if ($value !== '__ZEN_MISSING__') {
                return $value;
            }
        }

        $envVal = getenv($key);
        if ($envVal !== false && $envVal !== '') {
            return $envVal;
        }

        return $default;
    }

    public static function set(string $key, mixed $value): void
    {
        if (!static::$loaded) {
            static::load();
        }

        if (str_contains($key, '.')) {
            Arr::set(static::$items, $key, $value);
        } else {
            static::$items[$key] = $value;
        }
    }

    public static function all(): array
    {
        if (!static::$loaded) {
            static::load();
        }
        return static::$items;
    }

    public static function reset(): void
    {
        static::$items = [];
        static::$loaded = false;
    }

    public static function load(): void
    {
        $rootDir = dirname(__DIR__, 2);
        $cacheFile = $rootDir . '/storage/framework/config.php';
        if (file_exists($cacheFile)) {
            $cached = require $cacheFile;
            if (is_array($cached)) {
                static::$items = $cached;
                static::$loaded = true;
                return;
            }
        }

        $debugEnv = getenv('APP_DEBUG');
        $debug = $debugEnv === false
            ? true
            : in_array(strtolower((string)$debugEnv), ['true', '1', 'yes', 'on'], true);

        $items = [
            'app_name'      => getenv('APP_NAME') ?: 'Zen PHP Framework',
            'env'           => getenv('APP_ENV') ?: 'local',
            'debug'         => $debug,
            'url'           => getenv('BASE_URL') ?: 'http://localhost:8000',
            'key'           => getenv('APP_KEY') ?: '',
            'db_connection' => getenv('DB_CONNECTION') ?: 'sqlite',
            'db_host'       => getenv('DB_HOST') ?: '127.0.0.1',
            'db_port'       => getenv('DB_PORT') ?: '3306',
            'db_name'       => getenv('DB_NAME') ?: 'zen_db',
            'db_database'   => getenv('DB_DATABASE') ?: ($rootDir . '/database/database.sqlite'),
            'db_user'       => getenv('DB_USER') ?: 'root',
            'db_pass'       => getenv('DB_PASS') ?: '',
            'cache_driver'  => getenv('CACHE_DRIVER') ?: 'file',
            'queue_driver'  => getenv('QUEUE_DRIVER') ?: 'file',
            'log_channel'   => getenv('LOG_CHANNEL') ?: 'file',
        ];

        // Load modular config files from config/*.php
        $configDir = $rootDir . '/config';
        if (is_dir($configDir)) {
            foreach (glob($configDir . '/*.php') ?: [] as $file) {
                $name = basename($file, '.php');
                $loaded = require $file;
                if (is_array($loaded)) {
                    $items[$name] = $loaded;
                }
            }
        }

        static::$items = $items;
        static::$loaded = true;
    }

    public static function cache(): bool
    {
        static::reset();
        static::load();
        $dir = dirname(__DIR__, 2) . '/storage/framework';
        if (!file_exists($dir)) {
            mkdir($dir, 0775, true);
        }
        $cacheFile = $dir . '/config.php';
        $export = "<?php\n\nreturn " . var_export(static::$items, true) . ";\n";
        return file_put_contents($cacheFile, $export) !== false;
    }

    public static function clearCache(): bool
    {
        static::reset();
        $cacheFile = dirname(__DIR__, 2) . '/storage/framework/config.php';
        if (file_exists($cacheFile)) {
            return @unlink($cacheFile);
        }
        return true;
    }

    public static function isCached(): bool
    {
        return file_exists(dirname(__DIR__, 2) . '/storage/framework/config.php');
    }
}

/**
 * Legacy database constants from environment (kept for backward compatibility)
 */
if (!defined('DB_CONNECTION')) define('DB_CONNECTION', getenv('DB_CONNECTION') ?: 'sqlite');
if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
if (!defined('DB_PORT')) define('DB_PORT', getenv('DB_PORT') ?: '3306');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'zen_db');
