<?php

namespace App\Core;

class App
{
    private static array $resolvedPaths = [];
    private static array $viewNamespaces = [];
    private static ?string $basePath = null;
    private static ?bool $viteOnlineCache = null;

    /**
     * Register a view namespace (used by Plugins so `view('plugin::index')` works!).
     */
    public static function addViewNamespace(string $namespace, string $directory): void
    {
        self::$viewNamespaces[strtolower(trim($namespace))] = rtrim(str_replace('\\', '/', $directory), '/');
    }

    protected static function getBasePath(): string
    {
        if (self::$basePath === null) {
            self::$basePath = dirname(__DIR__, 2);
        }
        return self::$basePath;
    }

    /**
     * Get active dynamic frontend mode: 'pulse' | 'inertia' | 'hybrid' | 'api'
     */
    public static function frontendMode(): string
    {
        $mode = strtolower((string) Config::get('frontend.mode', getenv('ZEN_FRONTEND') ?: 'inertia'));
        return in_array($mode, ['pulse', 'inertia', 'hybrid', 'api'], true) ? $mode : 'inertia';
    }

    public static function isInertiaEnabled(): bool
    {
        return in_array(self::frontendMode(), ['inertia', 'hybrid'], true);
    }

    public static function isPulseEnabled(): bool
    {
        return in_array(self::frontendMode(), ['pulse', 'hybrid'], true);
    }

    /**
     * Resolve view/component/layout paths safely BEFORE extracting user data (prevents variable-overwrite LFI).
     */
    protected static function assertSafeTemplateName(string $name): string
    {
        $clean = str_replace('.', '/', trim($name));
        if (str_contains($clean, '..') || str_contains($clean, "\0")) {
            throw new \InvalidArgumentException("Invalid template path: {$name}");
        }
        return $clean;
    }

    protected static function resolveTemplateFile(string $baseDir, string $cleanName): ?string
    {
        $zenFile = $baseDir . '/' . $cleanName . '.zen.php';
        if (is_file($zenFile)) {
            return $zenFile;
        }
        $phpFile = $baseDir . '/' . $cleanName . '.php';
        if (is_file($phpFile)) {
            return $phpFile;
        }
        return null;
    }

    public static function View(string $view, array $data = []): void
    {
        $key = 'view:' . $view;
        if (!isset(self::$resolvedPaths[$key])) {
            if (str_contains($view, '::')) {
                [$ns, $rel] = explode('::', $view, 2);
                $nsKey = strtolower(trim($ns));
                $baseDir = self::$viewNamespaces[$nsKey] ?? null;
                if ($baseDir === null) {
                    throw new \RuntimeException("View namespace '{$ns}' is not registered.");
                }
                $cleanView = self::assertSafeTemplateName($rel);
                $resolved = self::resolveTemplateFile($baseDir, $cleanView);
                self::$resolvedPaths[$key] = $resolved ?? ($baseDir . '/' . $cleanView . '.php');
            } else {
                $cleanView = self::assertSafeTemplateName($view);
                $resolved = self::resolveTemplateFile(static::getBasePath() . '/app/views', $cleanView);
                self::$resolvedPaths[$key] = $resolved ?? (static::getBasePath() . '/app/views/' . $cleanView . '.php');
            }
        }

        $__zenViewPath = self::$resolvedPaths[$key];
        if (!file_exists($__zenViewPath)) {
            throw new \RuntimeException("View file '{$view}' not found at [{$__zenViewPath}].");
        }

        // Compile Blade-style syntax ({{ }}, @if, @php, etc.) with automatic mtime caching
        $compiledMin = static::getBasePath() . '/storage/framework/views/' . md5($__zenViewPath . ':min') . '.php';
        if (is_file($compiledMin) && @filemtime($compiledMin) >= @filemtime($__zenViewPath)) {
            $__zenViewPath = $compiledMin;
        } else {
            $__zenViewPath = ViewCompiler::compileFile($__zenViewPath);
        }

        ob_start();
        (static function (string $__path, array $__data): void {
            extract($__data, EXTR_SKIP);
            require $__path;
        })($__zenViewPath, $data);
        $rendered = (string) ob_get_clean();

        // Support Blade-style `@extends('layouts.main')` seamlessly!
        $extended = ViewSection::consumeExtendedLayout();
        if ($extended !== null) {
            self::View($extended, $data);
            return;
        }

        echo $rendered;
    }

    public static function Component(string $component, array $data = []): void
    {
        $key = 'comp:' . $component;
        if (!isset(self::$resolvedPaths[$key])) {
            $cleanComponent = self::assertSafeTemplateName($component);
            $resolved = self::resolveTemplateFile(static::getBasePath() . '/app/views/components', $cleanComponent);
            self::$resolvedPaths[$key] = $resolved ?? (static::getBasePath() . '/app/views/components/' . $cleanComponent . '.php');
        }

        $__zenComponentPath = self::$resolvedPaths[$key];
        if (!file_exists($__zenComponentPath)) {
            throw new \RuntimeException("Component file '{$component}' not found at [{$__zenComponentPath}].");
        }

        $__zenComponentPath = ViewCompiler::compileFile($__zenComponentPath);

        (static function (string $__path, array $__data): void {
            extract($__data, EXTR_SKIP);
            require $__path;
        })($__zenComponentPath, $data);
    }

    public static function Layout(string $layout, ?string $view = null, array $data = []): void
    {
        $data['content_view'] = $view;
        $data['data'] = $data;

        $key = 'layout:' . $layout;
        if (!isset(self::$resolvedPaths[$key])) {
            $cleanLayout = self::assertSafeTemplateName($layout);
            $resolved = self::resolveTemplateFile(static::getBasePath() . '/app/views/layouts', $cleanLayout);
            self::$resolvedPaths[$key] = $resolved ?? (static::getBasePath() . '/app/views/layouts/' . $cleanLayout . '.php');
        }

        $__zenLayoutPath = self::$resolvedPaths[$key];
        if (!file_exists($__zenLayoutPath)) {
            throw new \RuntimeException("Layout file '{$layout}' not found at [{$__zenLayoutPath}].");
        }

        $__zenLayoutPath = ViewCompiler::compileFile($__zenLayoutPath);

        (static function (string $__path, array $__data): void {
            extract($__data, EXTR_SKIP);
            require $__path;
        })($__zenLayoutPath, $data);
    }

    /**
     * Render React 18 / Inertia SPA component container with props
     */
    public static function React(string $component, array $props = [], string $layout = 'app'): void
    {
        Inertia::render($component, $props, $layout);
    }

    /**
     * Render Vite assets (HMR dev client or compiled manifest assets) & Tailwind CDN fallback.
     * Dynamically includes React Refresh preamble only when React/JSX entrypoints are requested.
     */
    public static function Vite(array|string|null $entrypoints = null): string
    {
        if ($entrypoints === null) {
            $entrypoints = self::isInertiaEnabled()
                ? ['resources/css/app.css', 'resources/js/app.jsx']
                : ['resources/css/app.css'];
        }

        $entrypoints = is_array($entrypoints) ? $entrypoints : [$entrypoints];
        $rootDir = static::getBasePath();

        $validEntrypoints = [];
        $usesReact = false;
        foreach ($entrypoints as $entry) {
            $cleanEntry = ltrim((string)$entry, '/');
            if (file_exists($rootDir . '/' . $cleanEntry) || str_ends_with($cleanEntry, '.css')) {
                $validEntrypoints[] = $cleanEntry;
                if (str_ends_with($cleanEntry, '.jsx') || str_ends_with($cleanEntry, '.tsx')) {
                    $usesReact = true;
                }
            }
        }
        if (empty($validEntrypoints)) {
            $validEntrypoints = ['resources/css/app.css'];
        }

        $hotFile = $rootDir . '/hot';
        $isHotFile = file_exists($hotFile);
        $viteDevUrl = (string) Config::get('frontend.vite.dev_url', 'http://localhost:5173');

        if ($isHotFile) {
            $customHot = trim((string)@file_get_contents($hotFile));
            if ($customHot !== '') {
                $viteDevUrl = $customHot;
            }
        }
        $viteDevUrl = rtrim($viteDevUrl, '/');

        $viteOnline = false;
        if ($isHotFile) {
            if (self::$viteOnlineCache !== null) {
                $viteOnline = self::$viteOnlineCache;
            } else {
                $host = parse_url($viteDevUrl, PHP_URL_HOST) ?: '127.0.0.1';
                // CRITICAL WINDOWS FIX: resolve 'localhost' -> '127.0.0.1' to avoid 2-second IPv6 ::1 TCP timeout!
                if ($host === 'localhost') {
                    $host = '127.0.0.1';
                }
                $port = (int)(parse_url($viteDevUrl, PHP_URL_PORT) ?: 5173);
                $conn = @fsockopen($host, $port, $errno, $errstr, 0.03);
                if (is_resource($conn)) {
                    $viteOnline = true;
                    fclose($conn);
                }
                self::$viteOnlineCache = $viteOnline;
            }
        }

        $base = function_exists('baseUrl') ? rtrim(baseUrl(''), '/') : '';
        $html = '';

        if ($isHotFile && $viteOnline) {
            $html .= '<script type="module" src="' . e($viteDevUrl) . '/@vite/client"></script>' . "\n";

            if ($usesReact) {
                $html .= '<script type="module">
  import RefreshRuntime from "' . e($viteDevUrl) . '/@react-refresh";
  RefreshRuntime.injectIntoGlobalHook(window);
  window.$RefreshReg$ = () => {};
  window.$RefreshSig$ = () => (type) => type;
  window.__vite_plugin_react_preamble_installed__ = true;
</script>' . "\n";
            }

            foreach ($validEntrypoints as $entry) {
                if (str_ends_with($entry, '.css')) {
                    $html .= '<link rel="stylesheet" href="' . e($viteDevUrl . '/' . $entry) . '">' . "\n";
                } else {
                    $html .= '<script type="module" src="' . e($viteDevUrl . '/' . $entry) . '"></script>' . "\n";
                }
            }
        } else {
            $manifestFile = $rootDir . '/public/build/manifest.json';
            $manifest = file_exists($manifestFile) ? (json_decode((string)file_get_contents($manifestFile), true) ?: []) : [];
            $hasCssManifest = false;
            $emittedCss = [];

            foreach ($validEntrypoints as $entry) {
                if (isset($manifest[$entry]['file'])) {
                    $file = $manifest[$entry]['file'];
                    $assetUrl = $base . '/build/' . ltrim($file, '/');
                    if (str_ends_with($entry, '.css')) {
                        if (!isset($emittedCss[$assetUrl])) {
                            $emittedCss[$assetUrl] = true;
                            $html .= '<link rel="stylesheet" href="' . e($assetUrl) . '">' . "\n";
                        }
                        $hasCssManifest = true;
                    } else {
                        if (!empty($manifest[$entry]['css']) && is_array($manifest[$entry]['css'])) {
                            foreach ($manifest[$entry]['css'] as $cssFile) {
                                $cssUrl = $base . '/build/' . ltrim($cssFile, '/');
                                if (!isset($emittedCss[$cssUrl])) {
                                    $emittedCss[$cssUrl] = true;
                                    $html .= '<link rel="stylesheet" href="' . e($cssUrl) . '">' . "\n";
                                }
                                $hasCssManifest = true;
                            }
                        }
                        $html .= '<script type="module" src="' . e($assetUrl) . '"></script>' . "\n";
                    }
                }
            }

            if (!$hasCssManifest) {
                $html .= '<script src="https://cdn.tailwindcss.com"></script>' . "\n";
            }
        }

        return $html;
    }
}
