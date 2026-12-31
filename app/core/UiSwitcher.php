<?php

namespace App\Core;

/**
 * Dynamic Clean UI Mode Switcher (`php zen ui:switch <pulse|inertia|hybrid|api>`).
 *
 * Cleans up ALL files & frontend dependencies belonging to the previous UI mode
 * so the framework stays ultra-lightweight, while keeping built-in starter stubs
 * so users can switch between Pulse, Inertia React, Hybrid, and API anytime!
 */
class UiSwitcher
{
    public const VALID_MODES = ['pulse', 'inertia', 'hybrid', 'api'];

    public static function switch(string $mode, ?string $rootDir = null): array
    {
        $root = $rootDir ?? dirname(__DIR__, 2);
        $normalized = strtolower(trim($mode));
        if ($normalized === 'react') {
            $normalized = 'inertia';
        }

        if (!in_array($normalized, self::VALID_MODES, true)) {
            throw new \InvalidArgumentException(
                "Unsupported UI mode '{$mode}'. Valid modes: pulse, inertia, hybrid, api."
            );
        }

        $removed = [];
        $created = [];
        $bytesFreed = 0;

        // Always remove legacy heavy bootstrap bloat & hot/compiled view caches
        foreach (['public/bootstrap', 'hot', 'storage/framework/views', 'storage/framework/compiled.php'] as $junk) {
            $freed = self::removePath($root . '/' . $junk);
            if ($freed > 0) {
                $removed[] = $junk;
                $bytesFreed += $freed;
            }
        }

        if ($normalized === 'pulse') {
            foreach (['resources/js', 'public/build'] as $target) {
                $freed = self::removePath($root . '/' . $target);
                if ($freed > 0) {
                    $removed[] = $target;
                    $bytesFreed += $freed;
                }
            }
            $created = array_merge($created, self::scaffoldPulse($root));
            self::writeFile($root . '/package.json', self::pulsePackageJson());
            self::writeFile($root . '/vite.config.js', self::pulseViteConfig());
            self::writeFile($root . '/routes/web.php', self::pulseRoutes());
            $created[] = 'package.json';
            $created[] = 'vite.config.js';
            $created[] = 'routes/web.php';
        } elseif ($normalized === 'inertia') {
            foreach (['app/pulse', 'app/views/pulse', 'app/views/home', 'public/js/zen-pulse.js'] as $target) {
                $freed = self::removePath($root . '/' . $target);
                if ($freed > 0) {
                    $removed[] = $target;
                    $bytesFreed += $freed;
                }
            }
            $created = array_merge($created, self::scaffoldInertia($root));
            self::writeFile($root . '/package.json', self::inertiaPackageJson());
            self::writeFile($root . '/vite.config.js', self::inertiaViteConfig());
            self::writeFile($root . '/routes/web.php', self::inertiaRoutes());
            $created[] = 'package.json';
            $created[] = 'vite.config.js';
            $created[] = 'routes/web.php';
        } elseif ($normalized === 'api') {
            foreach ([
                'resources/js', 'resources/css', 'app/pulse', 'app/views/pulse',
                'app/views/home', 'public/js', 'public/css', 'public/build', 'vite.config.js',
            ] as $target) {
                $freed = self::removePath($root . '/' . $target);
                if ($freed > 0) {
                    $removed[] = $target;
                    $bytesFreed += $freed;
                }
            }
            self::writeFile($root . '/routes/web.php', self::apiRoutes());
            $created[] = 'routes/web.php';
        } elseif ($normalized === 'hybrid') {
            $created = array_merge($created, self::scaffoldPulse($root), self::scaffoldInertia($root));
            self::writeFile($root . '/package.json', self::inertiaPackageJson());
            self::writeFile($root . '/vite.config.js', self::inertiaViteConfig());
            self::writeFile($root . '/routes/web.php', self::hybridRoutes());
            $created[] = 'package.json';
            $created[] = 'vite.config.js';
            $created[] = 'routes/web.php';
        }

        self::updateEnv($root, 'ZEN_FRONTEND', $normalized);
        Config::clearCache();
        Route::clearCache();

        return [
            'mode'        => $normalized,
            'removed'     => array_values(array_unique($removed)),
            'created'     => array_values(array_unique($created)),
            'bytes_freed' => $bytesFreed,
        ];
    }

    protected static function updateEnv(string $root, string $key, string $value): void
    {
        $envPath = $root . '/.env';
        if (!file_exists($envPath) && file_exists($root . '/.env.example')) {
            copy($root . '/.env.example', $envPath);
        }
        if (!file_exists($envPath)) {
            file_put_contents($envPath, "{$key}={$value}\n");
        } else {
            $content = (string) file_get_contents($envPath);
            if (preg_match("/^{$key}=.*/m", $content)) {
                $content = (string) preg_replace("/^{$key}=.*$/m", "{$key}={$value}", $content);
            } else {
                $content = rtrim($content) . "\n{$key}={$value}\n";
            }
            file_put_contents($envPath, $content);
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    protected static function removePath(string $path): int
    {
        if (!file_exists($path)) {
            return 0;
        }
        if (is_file($path) || is_link($path)) {
            $size = @filesize($path) ?: 0;
            @unlink($path);
            return $size;
        }
        $total = 0;
        $items = array_diff(scandir($path) ?: [], ['.', '..']);
        foreach ($items as $item) {
            $total += self::removePath($path . '/' . $item);
        }
        @rmdir($path);
        return $total;
    }

    protected static function writeFile(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, $content);
    }

    protected static function scaffoldPulse(string $root): array
    {
        $created = [];
        self::writeFile($root . '/resources/css/app.css', self::tailwindCss());
        $created[] = 'resources/css/app.css';
        if (!file_exists($root . '/app/pulse/Counter.php')) {
            self::writeFile($root . '/app/pulse/Counter.php', self::pulseCounterClass());
            $created[] = 'app/pulse/Counter.php';
        }
        if (!file_exists($root . '/app/views/pulse/counter.php')) {
            self::writeFile($root . '/app/views/pulse/counter.php', self::pulseCounterView());
            $created[] = 'app/views/pulse/counter.php';
        }
        if (!file_exists($root . '/app/views/home/index.php')) {
            self::writeFile($root . '/app/views/home/index.php', self::pulseHomeView());
            $created[] = 'app/views/home/index.php';
        }
        if (!file_exists($root . '/public/js/zen-pulse.js')) {
            self::writeFile($root . '/public/js/zen-pulse.js', self::pulseClientJs());
            $created[] = 'public/js/zen-pulse.js';
        }
        return $created;
    }

    protected static function scaffoldInertia(string $root): array
    {
        $created = [];
        self::writeFile($root . '/resources/css/app.css', self::tailwindCss());
        $created[] = 'resources/css/app.css';
        if (!file_exists($root . '/resources/js/app.jsx')) {
            self::writeFile($root . '/resources/js/app.jsx', self::inertiaAppJsx());
            $created[] = 'resources/js/app.jsx';
        }
        if (!file_exists($root . '/resources/js/Pages/Dashboard.jsx')) {
            self::writeFile($root . '/resources/js/Pages/Dashboard.jsx', self::inertiaDashboardJsx());
            $created[] = 'resources/js/Pages/Dashboard.jsx';
        }
        return $created;
    }

    protected static function tailwindCss(): string
    {
        return <<<'CSS'
@import "tailwindcss";

@source "../../app/views/**/*.php";
@source "../../app/pulse/**/*.php";
@source "../../resources/js/**/*.{js,jsx,ts,tsx}";

@theme {
  --font-sans: "Plus Jakarta Sans", "Inter", system-ui, -apple-system, sans-serif;
  --font-mono: "Fira Code", ui-monospace, SFMono-Regular, monospace;
}

#zen-progress {
  position: fixed; top: 0; left: 0; height: 2.5px; width: 0;
  background: linear-gradient(90deg, #38bdf8, #818cf8);
  z-index: 9999; transition: width 0.2s ease, opacity 0.2s ease; opacity: 0; pointer-events: none;
}
[zen-loading] { display: none; }

CSS;
    }

    // --- Minimal Built-in Templates ---

    protected static function inertiaPackageJson(): string
    {
        return json_encode([
            'name'    => 'zen-php-framework',
            'private' => true,
            'version' => '10.0.0',
            'type'    => 'module',
            'scripts' => [
                'dev'   => 'vite',
                'build' => 'vite build',
                'serve' => 'php zen serve',
            ],
            'devDependencies' => [
                '@tailwindcss/vite'    => '^4.0.0',
                '@vitejs/plugin-react' => '^4.2.1',
                'tailwindcss'          => '^4.0.0',
                'vite'                 => '^5.1.4',
            ],
            'dependencies' => [
                '@inertiajs/react' => '^1.2.0',
                'react'            => '^18.2.0',
                'react-dom'        => '^18.2.0',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    protected static function pulsePackageJson(): string
    {
        return json_encode([
            'name'    => 'zen-php-pulse',
            'private' => true,
            'version' => '10.0.0',
            'type'    => 'module',
            'scripts' => [
                'dev'   => 'vite',
                'build' => 'vite build',
                'serve' => 'php zen serve',
            ],
            'devDependencies' => [
                '@tailwindcss/vite' => '^4.0.0',
                'tailwindcss'       => '^4.0.0',
                'vite'              => '^5.1.4',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    protected static function inertiaViteConfig(): string
    {
        return <<<'JS'
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  publicDir: false,
  plugins: [
    react(),
    tailwindcss(),
  ],
  optimizeDeps: {
    include: ['react', 'react-dom', 'react-dom/client', '@inertiajs/react'],
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
    cors: true,
  },
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: 'manifest.json',
    rollupOptions: {
      input: [
        'resources/css/app.css',
        'resources/js/app.jsx',
      ],
    },
  },
});

JS;
    }

    protected static function pulseViteConfig(): string
    {
        return <<<'JS'
import { defineConfig } from 'vite';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
  publicDir: false,
  plugins: [
    tailwindcss(),
  ],
  optimizeDeps: {
    noDiscovery: true,
    include: [],
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    strictPort: true,
    cors: true,
  },
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: 'manifest.json',
    rollupOptions: {
      input: [
        'resources/css/app.css',
      ],
    },
  },
});

JS;
    }

    protected static function inertiaRoutes(): string
    {
        return <<<'PHP'
<?php

use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Core\OpenApiGenerator;
use App\Core\Response;
use App\Core\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/docs', fn() => view('docs.swagger'))->name('docs');
Route::get('/docs/scalar', fn() => view('docs.scalar'))->name('docs.scalar');
Route::get('/docs/openapi.json', fn() => Response::make()->json(OpenApiGenerator::generate(), 200))->name('docs.openapi');
Route::get('/docs/postman.json', fn() => Response::make()->json(OpenApiGenerator::exportPostman(), 200))->name('docs.postman');
Route::get('/health', [HealthController::class, 'liveness'])->name('health');
Route::get('/ready', [HealthController::class, 'readiness'])->name('ready');

PHP;
    }

    protected static function pulseRoutes(): string
    {
        return <<<'PHP'
<?php

use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\PulseController;
use App\Controllers\RealtimeController;
use App\Core\OpenApiGenerator;
use App\Core\Response;
use App\Core\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::post('/_zen/pulse', [PulseController::class, 'handle'])->name('zen.pulse');
Route::get('/_zen/sse', [RealtimeController::class, 'stream'])->name('zen.sse');
Route::get('/docs', fn() => view('docs.swagger'))->name('docs');
Route::get('/docs/scalar', fn() => view('docs.scalar'))->name('docs.scalar');
Route::get('/docs/openapi.json', fn() => Response::make()->json(OpenApiGenerator::generate(), 200))->name('docs.openapi');
Route::get('/docs/postman.json', fn() => Response::make()->json(OpenApiGenerator::exportPostman(), 200))->name('docs.postman');
Route::get('/health', [HealthController::class, 'liveness'])->name('health');
Route::get('/ready', [HealthController::class, 'readiness'])->name('ready');

PHP;
    }

    protected static function apiRoutes(): string
    {
        return <<<'PHP'
<?php

use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Core\OpenApiGenerator;
use App\Core\Response;
use App\Core\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/docs', fn() => view('docs.swagger'))->name('docs');
Route::get('/docs/scalar', fn() => view('docs.scalar'))->name('docs.scalar');
Route::get('/docs/openapi.json', fn() => Response::make()->json(OpenApiGenerator::generate(), 200))->name('docs.openapi');
Route::get('/docs/postman.json', fn() => Response::make()->json(OpenApiGenerator::exportPostman(), 200))->name('docs.postman');
Route::get('/health', [HealthController::class, 'liveness'])->name('health');
Route::get('/ready', [HealthController::class, 'readiness'])->name('ready');

PHP;
    }

    protected static function hybridRoutes(): string
    {
        return <<<'PHP'
<?php

use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\PulseController;
use App\Controllers\RealtimeController;
use App\Core\OpenApiGenerator;
use App\Core\Response;
use App\Core\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');
Route::post('/_zen/pulse', [PulseController::class, 'handle'])->name('zen.pulse');
Route::get('/_zen/sse', [RealtimeController::class, 'stream'])->name('zen.sse');
Route::get('/docs', fn() => view('docs.swagger'))->name('docs');
Route::get('/docs/scalar', fn() => view('docs.scalar'))->name('docs.scalar');
Route::get('/docs/openapi.json', fn() => Response::make()->json(OpenApiGenerator::generate(), 200))->name('docs.openapi');
Route::get('/docs/postman.json', fn() => Response::make()->json(OpenApiGenerator::exportPostman(), 200))->name('docs.postman');
Route::get('/health', [HealthController::class, 'liveness'])->name('health');
Route::get('/ready', [HealthController::class, 'readiness'])->name('ready');

PHP;
    }

    protected static function pulseCounterClass(): string
    {
        return <<<'PHP'
<?php

namespace App\Pulse;

use App\Core\App;
use App\Core\ZenPulseComponent;

class Counter extends ZenPulseComponent
{
    public int $count = 0;
    public string $name = 'Zen Developer';

    public function increment(int $amount = 1): void { $this->count += $amount; }
    public function decrement(int $amount = 1): void { $this->count -= $amount; }
    public function reset(): void { $this->count = 0; }
    public function resetCount(): void { $this->reset(); }

    public function render(): string
    {
        ob_start();
        App::View('pulse/counter', ['count' => $this->count, 'name' => $this->name]);
        return (string) ob_get_clean();
    }
}

PHP;
    }

    protected static function pulseCounterView(): string
    {
        return <<<'HTML'
<div class="p-6 bg-slate-900 border border-slate-800 text-white rounded-2xl text-center max-w-md mx-auto shadow-2xl space-y-5">
    <span class="inline-block px-3 py-1 rounded-full text-xs font-mono uppercase tracking-wider bg-sky-500/10 text-sky-400 border border-sky-500/20">
        Zen Pulse Live Component
    </span>
    <div>
        <p class="text-sm text-slate-400">Halo, <strong class="text-white"><?= e($name ?? 'Zen Developer') ?></strong>!</p>
        <h2 class="text-5xl font-black text-sky-400 font-mono my-3"><?= (int)($count ?? 0) ?></h2>
    </div>
    <div class="flex justify-center gap-3">
        <button zen-click="decrement" class="px-4 py-2.5 bg-slate-800 hover:bg-slate-700 text-slate-200 font-semibold rounded-xl border border-slate-700 transition cursor-pointer">-1</button>
        <button zen-click="increment" class="px-5 py-2.5 bg-sky-500 hover:bg-sky-400 text-slate-950 font-bold rounded-xl shadow-lg transition cursor-pointer">+ Increment</button>
        <button zen-click="reset" class="px-4 py-2.5 bg-slate-800 hover:bg-slate-700 text-slate-300 font-semibold rounded-xl border border-slate-700 transition cursor-pointer">Reset</button>
    </div>
    <div class="pt-3 border-t border-slate-800">
        <input type="text" zen-model="name" value="<?= e($name ?? '') ?>" placeholder="Ketik nama Anda..." class="w-full px-3 py-2 text-sm bg-slate-950 border border-slate-700 rounded-lg text-slate-100 focus:outline-none focus:border-sky-400">
    </div>
</div>

HTML;
    }

    protected static function pulseHomeView(): string
    {
        return <<<'HTML'
<section class="max-w-4xl mx-auto px-4 py-14 space-y-10">
    <div class="text-center space-y-4">
        <div class="inline-flex items-center gap-2 px-3.5 py-1.5 rounded-full bg-sky-500/10 border border-sky-500/20 text-sky-400 text-xs font-mono">
            <span>⚡ Zen PHP Framework v10.0.0</span>
            <span>&bull;</span>
            <span>Mode: <?= e(strtoupper(\App\Core\App::frontendMode())) ?></span>
        </div>
        <h1 class="text-4xl sm:text-5xl font-black tracking-tight text-white"><?= e($title ?? 'Zen PHP Framework') ?></h1>
        <p class="text-slate-400 max-w-2xl mx-auto text-base leading-relaxed">
            Ultra-lightweight, ramah pemula, AI-Agent-Native, dan siap Monolith ke Microservices.
        </p>
        <div class="flex flex-wrap justify-center gap-3 pt-2">
            <a href="<?= e(route('docs')) ?>" class="px-5 py-2.5 bg-slate-800 hover:bg-slate-700 text-slate-100 font-semibold rounded-xl border border-slate-700 transition">📘 API Docs</a>
            <a href="/health" class="px-5 py-2.5 bg-emerald-500/10 hover:bg-emerald-500/20 text-emerald-400 font-mono text-sm rounded-xl border border-emerald-500/30 transition">/health</a>
        </div>
    </div>
    <div><?= pulse('Counter') ?></div>
</section>

HTML;
    }

    protected static function pulseClientJs(): string
    {
        $stub = __DIR__ . '/zen-pulse.stub.js';
        if (is_file($stub)) {
            return (string) file_get_contents($stub);
        }
        $source = dirname(__DIR__, 2) . '/public/js/zen-pulse.js';
        return is_file($source) ? (string) file_get_contents($source) : '';
    }

    protected static function inertiaAppJsx(): string
    {
        return <<<'JSX'
import '../css/app.css';
import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';

createInertiaApp({
  resolve: name => {
    const pages = import.meta.glob('./Pages/**/*.jsx', { eager: true });
    const cleanName = name.replace(/^Pages\//, '');
    const match = pages[`./Pages/${cleanName}.jsx`] || pages[`./${name}.jsx`];
    return match ? match.default : Object.values(pages)[0].default;
  },
  setup({ el, App, props }) {
    createRoot(el).render(<App {...props} />);
  },
});

JSX;
    }

    protected static function inertiaDashboardJsx(): string
    {
        return <<<'JSX'
import React, { useState } from 'react';
import { Head } from '@inertiajs/react';

export default function Dashboard({
  title = 'Zen PHP React Inertia Dashboard',
  user = { name: 'Developer' },
  mode = 'inertia',
}) {
  const [count, setCount] = useState(0);

  return (
    <>
      <Head title={title} />
      <div className="min-h-screen bg-slate-950 text-slate-100 flex flex-col items-center justify-center p-6 font-sans">
        <div className="max-w-2xl w-full bg-slate-900/90 border border-slate-800 rounded-3xl p-8 md:p-10 shadow-2xl text-center space-y-8">
          <div className="inline-flex items-center justify-center w-20 h-20 bg-sky-500/10 text-sky-400 border border-sky-500/20 rounded-2xl text-4xl mx-auto">⚡</div>
          <div>
            <h1 className="text-3xl sm:text-4xl font-black tracking-tight text-white mb-3">{title}</h1>
            <p className="text-slate-400 text-sm sm:text-base max-w-lg mx-auto">
              Halo <span className="text-sky-400 font-bold">{user.name}</span>! Berjalan di <strong className="text-white">Zen PHP v10.0.0</strong> via <strong className="text-sky-400">Inertia.js + React 18 + TailwindCSS v4</strong>.
            </p>
          </div>
          <div className="bg-slate-950/80 p-6 rounded-2xl border border-slate-800 flex flex-col items-center gap-4">
            <span className="text-xs uppercase tracking-widest text-slate-500 font-mono font-bold">Inertia React Counter</span>
            <div className="text-6xl font-black text-sky-400 font-mono my-2">{count}</div>
            <div className="flex gap-3">
              <button onClick={() => setCount(count + 1)} className="px-6 py-3 bg-sky-500 hover:bg-sky-400 text-slate-950 font-extrabold rounded-xl cursor-pointer">+ Increment</button>
              <button onClick={() => setCount(0)} className="px-5 py-3 bg-slate-800 hover:bg-slate-700 text-slate-300 font-semibold rounded-xl border border-slate-700 cursor-pointer">Reset</button>
            </div>
          </div>
          <div className="pt-4 border-t border-slate-800/80 text-xs text-slate-500 flex justify-between px-2 font-mono">
            <span>Zen PHP v10.0.0 ({mode})</span>
            <a href="/docs" className="text-sky-400 hover:underline">Swagger API Docs</a>
          </div>
        </div>
      </div>
    </>
  );
}

JSX;
    }
}
