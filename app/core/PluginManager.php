<?php

namespace App\Core;

/**
 * Zen PHP Extensible Plugin Manager
 *
 * Automatically discovers, autoloads (`Plugins\<Name>\...`), registers, boots,
 * and manages plugins located inside `plugins/<PluginName>/` without touching composer.json!
 */
class PluginManager
{
    protected static ?string $customPath = null;
    protected static bool $autoloaderRegistered = false;
    protected static bool $booted = false;

    /** @var array<string, array> */
    protected static array $manifests = [];

    /** @var array<string, Plugin> */
    protected static array $loaded = [];

    public static function getPluginsPath(): string
    {
        return static::$customPath ?? (dirname(__DIR__, 2) . '/plugins');
    }

    public static function setPluginsPath(?string $path): void
    {
        static::$customPath = $path !== null ? rtrim(str_replace('\\', '/', $path), '/') : null;
        static::reset(false);
    }

    public static function reset(bool $resetCustomPath = true): void
    {
        if ($resetCustomPath) {
            static::$customPath = null;
        }
        static::$manifests = [];
        static::$loaded = [];
        static::$booted = false;
    }

    /**
     * Register dynamic PSR-4 autoloader for `Plugins\*` namespace -> `<pluginsPath>/*`.
     */
    public static function registerAutoloader(): void
    {
        if (static::$autoloaderRegistered) {
            return;
        }
        static::$autoloaderRegistered = true;

        spl_autoload_register(function (string $class): void {
            if (!str_starts_with($class, 'Plugins\\')) {
                return;
            }
            $relative = substr($class, strlen('Plugins\\'));
            $file = static::getPluginsPath() . '/' . str_replace('\\', '/', $relative) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    /**
     * Discover all plugins (both enabled and disabled) inside `plugins/`.
     */
    public static function discover(): array
    {
        static::registerAutoloader();
        $baseDir = static::getPluginsPath();
        $found = [];

        if (!is_dir($baseDir)) {
            static::$manifests = [];
            return [];
        }

        foreach (glob($baseDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $dirName = basename($dir);
            $manifestFile = $dir . '/plugin.json';

            $meta = [
                'name'        => $dirName,
                'folder'      => $dirName,
                'version'     => '1.0.0',
                'description' => '',
                'author'      => '',
                'enabled'     => true,
                'provider'    => "Plugins\\{$dirName}\\{$dirName}Plugin",
                'path'        => str_replace('\\', '/', $dir),
            ];

            if (is_file($manifestFile)) {
                $decoded = json_decode((string) file_get_contents($manifestFile), true);
                if (is_array($decoded)) {
                    $meta = array_merge($meta, $decoded, [
                        'folder' => $dirName,
                        'path'   => str_replace('\\', '/', $dir),
                    ]);
                }
            }

            $found[$dirName] = $meta;
        }

        ksort($found);
        static::$manifests = $found;
        return $found;
    }

    /**
     * Two-phase boot:
     *  1. Instantiate & call `register(Container)` on every enabled plugin.
     *  2. Register view namespaces & call `boot(Container)` on every enabled plugin.
     */
    public static function boot(?Container $container = null): void
    {
        if (static::$booted) {
            return;
        }
        static::$booted = true;

        $app = $container ?? Container::getInstance();
        $manifests = static::discover();

        // Phase 1: Instantiate & Register
        foreach ($manifests as $key => $meta) {
            if (empty($meta['enabled'])) {
                continue;
            }
            $providerClass = (string)($meta['provider'] ?? '');
            if ($providerClass === '' || !class_exists($providerClass) || !is_subclass_of($providerClass, Plugin::class)) {
                continue;
            }

            /** @var Plugin $plugin */
            $plugin = $app->make($providerClass);
            $plugin->setContext($meta['path'], $meta);
            $plugin->register($app);
            static::$loaded[$key] = $plugin;
        }

        // Phase 2: Boot & Register Namespaced Views
        foreach (static::$loaded as $plugin) {
            $viewsDir = $plugin->viewsPath();
            if ($viewsDir !== null) {
                App::addViewNamespace($plugin->slug(), $viewsDir);
            }
            $plugin->boot($app);
        }
    }

    /**
     * Load routes from all enabled plugins (`routes()` method + auto `routes.php` / `api.php`).
     */
    public static function loadRoutes(): void
    {
        if (!static::$booted) {
            static::boot();
        }

        foreach (static::$loaded as $plugin) {
            $plugin->routes();
            $base = $plugin->getBasePath();
            if (is_file($base . '/routes.php')) {
                require $base . '/routes.php';
            }
            if (is_file($base . '/api.php')) {
                require $base . '/api.php';
            }
        }
    }

    /**
     * Collect all custom CLI commands registered by enabled plugins.
     */
    public static function commands(): array
    {
        if (!static::$booted) {
            static::boot();
        }

        $all = [];
        foreach (static::$loaded as $plugin) {
            foreach ($plugin->commands() as $cmdName => $def) {
                if (is_callable($def)) {
                    $all[$cmdName] = [
                        'plugin'      => $plugin->name(),
                        'description' => 'Plugin command from ' . $plugin->name(),
                        'handler'     => $def,
                    ];
                } elseif (is_array($def) && isset($def['handler']) && is_callable($def['handler'])) {
                    $all[$cmdName] = [
                        'plugin'      => $plugin->name(),
                        'description' => (string)($def['description'] ?? 'Plugin command'),
                        'handler'     => $def['handler'],
                    ];
                }
            }
        }
        return $all;
    }

    /**
     * Collect migration directories from all enabled plugins.
     */
    public static function migrationPaths(): array
    {
        if (!static::$booted) {
            static::boot();
        }

        $paths = [];
        foreach (static::$loaded as $plugin) {
            $dir = $plugin->migrationsPath();
            if ($dir !== null && is_dir($dir)) {
                $paths[] = $dir;
            }
        }
        return $paths;
    }

    /**
     * Return all discovered plugin manifests (for CLI `plugin:list` & `ai:context`).
     */
    public static function all(): array
    {
        return static::discover();
    }

    /**
     * Return instantiated enabled Plugin objects.
     *
     * @return array<string, Plugin>
     */
    public static function loaded(): array
    {
        if (!static::$booted) {
            static::boot();
        }
        return static::$loaded;
    }

    /**
     * Enable or disable a plugin by folder/name cleanly in its `plugin.json`.
     */
    public static function setEnabled(string $name, bool $enabled): bool
    {
        $manifests = static::discover();
        $matchKey = null;
        foreach ($manifests as $key => $meta) {
            if (strcasecmp($key, $name) === 0 || strcasecmp((string)$meta['name'], $name) === 0) {
                $matchKey = $key;
                break;
            }
        }

        if ($matchKey === null) {
            return false;
        }

        $meta = $manifests[$matchKey];
        $manifestFile = $meta['path'] . '/plugin.json';
        $data = is_file($manifestFile) ? (json_decode((string)file_get_contents($manifestFile), true) ?: []) : [];
        $data['name'] ??= $meta['name'];
        $data['version'] ??= $meta['version'];
        $data['provider'] ??= $meta['provider'];
        $data['enabled'] = $enabled;

        $ok = file_put_contents($manifestFile, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false;
        static::reset(false);
        return $ok;
    }

    /**
     * Scaffold a complete, ready-to-use plugin skeleton inside `plugins/<Name>/`.
     */
    public static function scaffold(string $rawName, ?string $targetBaseDir = null): array
    {
        $name = ucfirst((string) preg_replace('/[^a-zA-Z0-9]/', '', $rawName));
        if ($name === '') {
            throw new \InvalidArgumentException('Invalid plugin name.');
        }

        $slug = Str::slug($name);
        $base = ($targetBaseDir ?? static::getPluginsPath()) . '/' . $name;

        if (is_dir($base)) {
            throw new \RuntimeException("Plugin [{$name}] already exists at {$base}.");
        }

        foreach (['Controllers', 'Services', 'views', 'migrations'] as $sub) {
            mkdir("{$base}/{$sub}", 0775, true);
        }

        $manifest = [
            'name'         => $name,
            'version'      => '1.0.0',
            'description'  => "{$name} plugin for Zen PHP Framework",
            'author'       => 'Developer',
            'enabled'      => true,
            'provider'     => "Plugins\\{$name}\\{$name}Plugin",
            'requires_zen' => '>=10.0.0',
        ];
        file_put_contents("{$base}/plugin.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        file_put_contents("{$base}/Services/{$name}Service.php", <<<PHP
<?php

namespace Plugins\\{$name}\\Services;

class {$name}Service
{
    public function status(): array
    {
        return [
            'plugin'  => '{$name}',
            'version' => '1.0.0',
            'status'  => 'active',
        ];
    }
}

PHP);

        file_put_contents("{$base}/Controllers/{$name}Controller.php", <<<PHP
<?php

namespace Plugins\\{$name}\\Controllers;

use App\\Core\\ApiResponse;
use App\\Core\\Controller;
use App\\Core\\Response;
use Plugins\\{$name}\\Services\\{$name}Service;

class {$name}Controller extends Controller
{
    use ApiResponse;

    // Automatically injected via Zen IoC Container Auto-Wiring!
    public function __construct(private {$name}Service \$service) {}

    public function index(): Response
    {
        return \$this->sendSuccess(\$this->service->status(), '{$name} plugin is active');
    }
}

PHP);

        file_put_contents("{$base}/{$name}Plugin.php", <<<PHP
<?php

namespace Plugins\\{$name};

use App\\Core\\Container;
use App\\Core\\Plugin;
use Plugins\\{$name}\\Services\\{$name}Service;

class {$name}Plugin extends Plugin
{
    public function register(Container \$app): void
    {
        \$app->singleton({$name}Service::class);
    }

    public function boot(Container \$app): void
    {
        // Register event listeners, Gate abilities, or global hooks here
    }

    public function commands(): array
    {
        return [
            '{$slug}:info' => [
                'description' => 'Show {$name} plugin status',
                'handler'     => function (array \$args): void {
                    \$info = app({$name}Service::class)->status();
                    echo json_encode(\$info, JSON_PRETTY_PRINT) . "\\n";
                },
            ],
        ];
    }
}

PHP);

        file_put_contents("{$base}/api.php", <<<PHP
<?php

use App\\Core\\Route;
use App\\Middleware\\CorsMiddleware;
use Plugins\\{$name}\\Controllers\\{$name}Controller;

Route::group(['prefix' => '/api/v1/plugins/{$slug}', 'middleware' => [CorsMiddleware::class]], function () {
    Route::get('/', [{$name}Controller::class, 'index'])->name('plugins.{$slug}.index');
});

PHP);

        file_put_contents("{$base}/views/index.zen.php", <<<HTML
<div class="p-6 rounded-2xl bg-slate-900 border border-slate-800 text-white">
    <h2 class="text-xl font-bold">{{ \$title ?? '{$name} Plugin' }}</h2>
    <p class="text-sm text-slate-400 mt-1">Rendered from namespaced plugin view: <code>{$slug}::index</code></p>
</div>

HTML);

        return [
            'name'     => $name,
            'slug'     => $slug,
            'path'     => $base,
            'endpoint' => "/api/v1/plugins/{$slug}",
            'command'  => "php zen {$slug}:info",
        ];
    }
}
