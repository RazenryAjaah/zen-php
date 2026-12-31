<?php

namespace App\Core;

use Database\Database;

/**
 * AI-Agent-Native Application Inspector & Health Doctor.
 *
 * Powers `php zen ai:context`, `php zen doctor --json`, and `php zen route:list --json`
 * so both beginners and AI coding agents get an instant, deterministic map of the app.
 */
class AiContextGenerator
{
    public static function inspect(?string $rootDir = null): array
    {
        $root = $rootDir ?? dirname(__DIR__, 2);

        $routes = [];
        foreach (Route::all() as $r) {
            $handler = is_array($r['callback'])
                ? (is_object($r['callback'][0]) ? get_class($r['callback'][0]) : $r['callback'][0]) . '@' . $r['callback'][1]
                : 'Closure';

            $routes[] = [
                'method'     => $r['method'],
                'uri'        => $r['original_uri'],
                'name'       => $r['name'],
                'handler'    => $handler,
                'middleware' => array_map(fn($m) => is_string($m) ? $m : 'Closure', $r['middleware']),
            ];
        }

        return [
            'framework' => [
                'name'          => 'Zen PHP Framework',
                'version'       => '11.0.0',
                'php_version'   => PHP_VERSION,
                'frontend_mode' => App::frontendMode(),
                'db_driver'     => Database::driver(),
                'cache_driver'  => getenv('CACHE_DRIVER') ?: 'file',
                'queue_driver'  => getenv('QUEUE_DRIVER') ?: 'file',
            ],
            'routes'           => $routes,
            'models'           => self::discoverModels($root),
            'services'         => self::listPhpClasses($root . '/app/services', 'App\\Services'),
            'repositories'     => self::listPhpClasses($root . '/app/repositories', 'App\\Repositories'),
            'pulse_components' => self::listPhpClasses($root . '/app/pulse', 'App\\Pulse'),
            'inertia_pages'      => self::listFilesRelative($root . '/resources/js/Pages', $root, 'jsx'),
            'modules'            => array_keys(ModuleLoader::discover()),
            'plugins'            => array_values(array_map(fn($p) => [
                'name'        => $p['name'],
                'version'     => $p['version'],
                'enabled'     => (bool)$p['enabled'],
                'description' => $p['description'],
            ], PluginManager::all())),
            'container_bindings' => Container::getInstance()->getBindings(),
            'env_keys'           => self::listEnvKeys($root . '/.env.example'),
        ];
    }

    public static function doctor(?string $rootDir = null): array
    {
        $root = $rootDir ?? dirname(__DIR__, 2);
        $checks = [];

        // 1. PHP Version
        $phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
        $checks[] = [
            'name'   => 'php_version',
            'status' => $phpOk ? 'ok' : 'fail',
            'detail' => PHP_VERSION,
            'fix'    => $phpOk ? null : 'Upgrade PHP to >= 8.0 (recommended 8.3)',
        ];

        // 2. Required Extensions
        $requiredExt = ['pdo', 'openssl', 'mbstring', 'json'];
        $missingExt = array_values(array_filter($requiredExt, fn($ext) => !extension_loaded($ext)));
        $checks[] = [
            'name'   => 'php_extensions',
            'status' => empty($missingExt) ? 'ok' : 'fail',
            'detail' => empty($missingExt) ? 'All core extensions loaded' : ('Missing: ' . implode(', ', $missingExt)),
            'fix'    => empty($missingExt) ? null : 'Install missing PHP extensions or use Docker (`docker compose up`)',
        ];

        // 3. .env & APP_KEY
        $envExists = is_file($root . '/.env');
        $hasKey = trim((string)(getenv('APP_KEY') ?: '')) !== '';
        $checks[] = [
            'name'   => 'env_file',
            'status' => $envExists ? 'ok' : 'warning',
            'detail' => $envExists ? '.env present' : '.env missing',
            'fix'    => $envExists ? null : 'Run `php zen init` or copy .env.example to .env',
        ];
        $checks[] = [
            'name'   => 'app_key',
            'status' => $hasKey ? 'ok' : 'fail',
            'detail' => $hasKey ? 'APP_KEY configured' : 'APP_KEY is empty',
            'fix'    => $hasKey ? null : 'Run `php zen key:generate`',
        ];

        // 4. Database connectivity
        try {
            $db = new Database();
            $dbOk = $db->ping();
            $checks[] = [
                'name'   => 'database',
                'status' => $dbOk ? 'ok' : 'fail',
                'detail' => 'Connected via ' . Database::driver(),
                'fix'    => $dbOk ? null : 'Check DB_* settings in .env or set DB_CONNECTION=sqlite',
            ];
        } catch (\Throwable $e) {
            $checks[] = [
                'name'   => 'database',
                'status' => 'fail',
                'detail' => Database::driver() . ': ' . $e->getMessage(),
                'fix'    => 'Set DB_CONNECTION=sqlite for zero-config or start MySQL/Docker (`docker compose --profile mysql up -d`)',
            ];
        }

        // 5. Storage writability
        $storageDir = $root . '/storage';
        $storageOk = is_dir($storageDir) && is_writable($storageDir);
        $checks[] = [
            'name'   => 'storage_writable',
            'status' => $storageOk ? 'ok' : 'fail',
            'detail' => $storageOk ? 'storage/ is writable' : 'storage/ is not writable',
            'fix'    => $storageOk ? null : 'Ensure storage/ directory exists with write permissions',
        ];

        // 6. Frontend config & Vite
        $mode = App::frontendMode();
        $viteHasReact = is_file($root . '/vite.config.js')
            && str_contains((string)file_get_contents($root . '/vite.config.js'), '@vitejs/plugin-react');
        $viteOk = ($mode === 'api' || $mode === 'pulse') || $viteHasReact;
        $checks[] = [
            'name'   => 'frontend_setup',
            'status' => $viteOk ? 'ok' : 'warning',
            'detail' => "Mode: {$mode}" . ($viteHasReact ? ' (Vite React plugin ready)' : ''),
            'fix'    => $viteOk ? null : 'Run `php zen ui:switch ' . $mode . '` to sync vite.config.js',
        ];

        $failures = count(array_filter($checks, fn($c) => $c['status'] === 'fail'));
        $warnings = count(array_filter($checks, fn($c) => $c['status'] === 'warning'));

        return [
            'healthy'  => $failures === 0,
            'failures' => $failures,
            'warnings' => $warnings,
            'checks'   => $checks,
        ];
    }

    protected static function discoverModels(string $root): array
    {
        $models = [];
        foreach (self::listPhpClasses($root . '/app/models', 'App\\Models') as $fqcn) {
            if (!class_exists($fqcn) || !is_subclass_of($fqcn, Model::class)) {
                continue;
            }
            $ref = new \ReflectionClass($fqcn);
            if ($ref->isAbstract()) {
                continue;
            }
            $instance = $ref->newInstanceWithoutConstructor();
            $tableProp = $ref->hasProperty('table') ? $ref->getProperty('table')->getValue($instance) : null;
            $fillableProp = $ref->hasProperty('fillable') ? $ref->getProperty('fillable')->getValue($instance) : [];
            $hiddenProp = $ref->hasProperty('hidden') ? $ref->getProperty('hidden')->getValue($instance) : [];

            $models[] = [
                'class'    => $fqcn,
                'table'    => $tableProp ?: strtolower($ref->getShortName()) . 's',
                'fillable' => $fillableProp,
                'hidden'   => $hiddenProp,
            ];
        }
        return $models;
    }

    protected static function listPhpClasses(string $dir, string $namespace): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $classes = [];
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $classes[] = $namespace . '\\' . basename($file, '.php');
        }
        sort($classes);
        return $classes;
    }

    protected static function listFilesRelative(string $dir, string $root, string $ext): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $items = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($it as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === strtolower($ext)) {
                $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $items[] = $rel;
            }
        }
        sort($items);
        return $items;
    }

    protected static function listEnvKeys(string $envFile): array
    {
        if (!is_file($envFile)) {
            return [];
        }
        $keys = [];
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            $keys[] = trim(explode('=', $trimmed, 2)[0]);
        }
        return $keys;
    }
}
