<?php

namespace App\Core;

/**
 * Base class for Zen PHP Plugins (`plugins/<Name>/<Name>Plugin.php`).
 *
 * Plugins have full access to the IoC Container, Routes, Middleware, Events, Gate,
 * Views (`plugin::view`), Migrations, and custom `php zen <command>` CLI commands!
 */
abstract class Plugin
{
    protected string $basePath = '';
    protected array $manifest = [];

    public function setContext(string $basePath, array $manifest = []): void
    {
        $this->basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $this->manifest = $manifest;
    }

    public function getBasePath(): string
    {
        return $this->basePath;
    }

    public function name(): string
    {
        return (string)($this->manifest['name'] ?? basename($this->basePath));
    }

    public function slug(): string
    {
        return Str::slug($this->name());
    }

    public function version(): string
    {
        return (string)($this->manifest['version'] ?? '1.0.0');
    }

    public function description(): string
    {
        return (string)($this->manifest['description'] ?? '');
    }

    /**
     * Phase 1: Register bindings, interfaces, and singletons into the IoC Container.
     */
    public function register(Container $app): void {}

    /**
     * Phase 2: Boot plugin after ALL plugins have registered (events, gates, middleware, schedules).
     */
    public function boot(Container $app): void {}

    /**
     * Optional custom route registration (in addition to auto-loaded routes.php / api.php).
     */
    public function routes(): void {}

    /**
     * Register custom CLI commands runnable via `php zen <command>`.
     * Return format:
     *   ['hello:world' => ['description' => 'Say hi', 'handler' => fn(array $args) => ...]]
     * or shorthand:
     *   ['hello:world' => fn(array $args) => ...]
     */
    public function commands(): array
    {
        return [];
    }

    /**
     * Optional directory containing plugin database migrations.
     */
    public function migrationsPath(): ?string
    {
        $dir = $this->basePath . '/migrations';
        return is_dir($dir) ? $dir : null;
    }

    /**
     * Optional directory containing plugin views (accessible via `view('slug::name')`).
     */
    public function viewsPath(): ?string
    {
        $dir = $this->basePath . '/views';
        return is_dir($dir) ? $dir : null;
    }
}
