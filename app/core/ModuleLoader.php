<?php

namespace App\Core;

/**
 * Modular Monolith -> Microservices Module Loader.
 *
 * Discovers self-contained domain modules inside `app/Modules/<ModuleName>/`.
 * Each module can contain:
 *   - module.json        (optional metadata: name, version, enabled)
 *   - routes.php         (web routes)
 *   - api.php            (API routes)
 *   - Controllers/, Services/, Repositories/, Models/, Database/Migrations/
 *
 * When a domain grows and needs to become a standalone microservice, the entire
 * `app/Modules/<ModuleName>` folder can be lifted into its own Zen PHP deployment.
 */
class ModuleLoader
{
    protected static array $modules = [];
    protected static bool $booted = false;

    public static function getModulesPath(): string
    {
        return dirname(__DIR__) . '/Modules';
    }

    public static function boot(): void
    {
        if (static::$booted) {
            return;
        }
        static::$booted = true;
        static::discover();
    }

    public static function reset(): void
    {
        static::$modules = [];
        static::$booted = false;
    }

    public static function discover(): array
    {
        $baseDir = static::getModulesPath();
        $found = [];

        if (!is_dir($baseDir)) {
            static::$modules = [];
            return [];
        }

        foreach (glob($baseDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $manifestFile = $dir . '/module.json';
            $meta = [
                'name'    => $name,
                'version' => '1.0.0',
                'enabled' => true,
                'path'    => $dir,
            ];

            if (is_file($manifestFile)) {
                $decoded = json_decode((string)file_get_contents($manifestFile), true);
                if (is_array($decoded)) {
                    $meta = array_merge($meta, $decoded, ['path' => $dir]);
                }
            }

            if ($meta['enabled']) {
                $found[$name] = $meta;
            }
        }

        static::$modules = $found;
        return $found;
    }

    public static function all(): array
    {
        if (!static::$booted) {
            static::boot();
        }
        return static::$modules;
    }

    public static function loadRoutes(): void
    {
        foreach (static::all() as $module) {
            $dir = $module['path'];
            if (is_file($dir . '/routes.php')) {
                require_once $dir . '/routes.php';
            }
            if (is_file($dir . '/api.php')) {
                require_once $dir . '/api.php';
            }
        }
    }
}
