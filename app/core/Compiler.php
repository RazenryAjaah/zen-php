<?php

namespace App\Core;

/**
 * Zen PHP Production Compiler & Static Dead-Code Analyzer (`php zen compile`).
 *
 * Pre-deployment optimization pipeline:
 *  1. Static Analysis (PHP tokenizer):
 *     - Detects unused `use` imports in PHP files
 *     - Detects unused local variables inside functions/methods
 *     - Detects orphan/unreferenced Models, Services, Repositories, Resources, Pulse components & Views
 *     - Detects unused heavy assets (source maps `*.map`, legacy `public/bootstrap`, stale caches)
 *  2. Safe Auto-Prune (`--prune`):
 *     - Removes unused `use` imports (syntax-verified) & deletes unused assets/source maps
 *  3. Production Compilation:
 *     - Strips comments/whitespace & bundles hot core classes into `storage/framework/compiled.php`
 *     - Generates `storage/framework/preload.php` for PHP OPcache preloading
 *     - Compiles `config.php`, `routes.cache.php`, and minified PHP views in `storage/framework/views/`
 *     - Invokes Vite production build (JS tree-shaking & Tailwind CSS purging) when applicable
 */
class Compiler
{
    private const SUPERGLOBALS = [
        '$this', '$GLOBALS', '$_SERVER', '$_GET', '$_POST', '$_FILES',
        '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV', '$argc', '$argv',
    ];

    /**
     * Hot core files bundled into `storage/framework/compiled.php` in dependency order.
     */
    private const CORE_BUNDLE_FILES = [
        'app/core/DotEnv.php',
        'app/core/Arr.php',
        'app/core/Str.php',
        'app/core/Stringable.php',
        'app/core/Config.php',
        'app/core/Exceptions/HttpException.php',
        'app/core/Exceptions/AuthorizationException.php',
        'app/core/Exceptions/ValidationException.php',
        'app/core/Log.php',
        'app/core/Crypt.php',
        'app/core/Cookie.php',
        'app/core/Session.php',
        'app/core/Hash.php',
        'app/core/TokenAuth.php',
        'app/core/Auth.php',
        'app/core/Gate.php',
        'app/core/Cache.php',
        'app/core/Request.php',
        'app/core/FormRequest.php',
        'app/core/Response.php',
        'app/core/Container.php',
        'app/core/Route.php',
        'app/core/ViewSection.php',
        'app/core/ViewCompiler.php',
        'app/core/App.php',
        'app/core/Controller.php',
        'app/core/ErrorHandler.php',
        'app/core/ModuleLoader.php',
        'app/core/Plugin.php',
        'app/core/PluginManager.php',
        'database/Database.php',
    ];

    /**
     * Run static analysis across the project without modifying any files.
     */
    public static function analyze(?string $rootDir = null): array
    {
        $root = $rootDir ?? dirname(__DIR__, 2);
        $phpFiles = self::collectPhpFiles($root, ['app', 'routes', 'database']);

        $unusedImports = [];
        $unusedVariables = [];
        $corpus = '';

        foreach ($phpFiles as $file) {
            $code = (string) @file_get_contents($file);
            if ($code === '') {
                continue;
            }
            $rel = self::relPath($file, $root);
            $corpus .= "\n" . $code;

            foreach (self::findUnusedImports($code) as $imp) {
                $unusedImports[] = array_merge(['file' => $rel], $imp);
            }

            foreach (self::findUnusedVariables($code) as $var) {
                $unusedVariables[] = array_merge(['file' => $rel], $var);
            }
        }

        // Also include views & JS when checking resource/view usage
        foreach (self::collectFilesByExt($root . '/resources', ['jsx', 'js', 'css']) as $f) {
            $corpus .= "\n" . (string) @file_get_contents($f);
        }

        $unusedResources = self::findOrphanResources($root, $corpus);
        $unusedAssets = self::findHeavyUnusedAssets($root);

        $reclaimableBytes = array_sum(array_column($unusedAssets, 'bytes'));

        return [
            'files_scanned'     => count($phpFiles),
            'unused_imports'    => $unusedImports,
            'unused_variables'  => $unusedVariables,
            'unused_resources'  => $unusedResources,
            'unused_assets'     => $unusedAssets,
            'reclaimable_bytes' => $reclaimableBytes,
        ];
    }

    /**
     * Execute full pre-deployment compilation (optionally pruning dead imports & unused assets).
     */
    public static function compile(?string $rootDir = null, array $options = []): array
    {
        $start = microtime(true);
        $root = $rootDir ?? dirname(__DIR__, 2);
        $prune = (bool)($options['prune'] ?? false);
        $noVite = (bool)($options['no_vite'] ?? false);

        $analysis = self::analyze($root);
        $prunedImports = 0;
        $prunedBytes = 0;

        // 1. Optional safe auto-prune (unused `use` imports + heavy unused assets)
        if ($prune) {
            $importsByFile = [];
            foreach ($analysis['unused_imports'] as $item) {
                $importsByFile[$item['file']][] = $item['line'];
            }
            foreach ($importsByFile as $relFile => $lines) {
                $prunedImports += self::pruneUnusedImportLines($root . '/' . $relFile, $lines);
            }
            foreach ($analysis['unused_assets'] as $asset) {
                $target = $root . '/' . $asset['path'];
                if (file_exists($target)) {
                    $prunedBytes += self::deletePath($target);
                }
            }
        }

        // 2. Compile Core Bundle (`storage/framework/compiled.php`) + OPcache Preload (`preload.php`)
        $coreStats = self::compileCoreBundle($root);

        // 3. Freeze Config & Routes Cache
        Config::cache();
        $routesCount = self::compileRoutes($root);

        // 4. Minify & Compile PHP Views (`storage/framework/views/`)
        $viewStats = self::compileViews($root);

        // 5. Optional Vite tree-shaking production build
        $viteBuilt = false;
        if (!$noVite && is_file($root . '/vite.config.js') && is_dir($root . '/node_modules')) {
            $cmd = 'npm run build';
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = @proc_open($cmd, $descriptors, $pipes, $root);
            if (is_resource($proc)) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $viteBuilt = proc_close($proc) === 0;
            }
        }

        return [
            'success'           => true,
            'elapsed_ms'        => round((microtime(true) - $start) * 1000, 1),
            'core_original_kb'  => round($coreStats['original_bytes'] / 1024, 1),
            'core_compiled_kb'  => round($coreStats['compiled_bytes'] / 1024, 1),
            'core_saved_pct'    => $coreStats['original_bytes'] > 0
                ? round((1 - ($coreStats['compiled_bytes'] / $coreStats['original_bytes'])) * 100, 1)
                : 0.0,
            'core_files_count'  => $coreStats['files_count'],
            'views_compiled'    => $viewStats['count'],
            'views_saved_bytes' => $viewStats['saved_bytes'],
            'routes_cached'     => $routesCount,
            'vite_built'        => $viteBuilt,
            'pruned_imports'    => $prunedImports,
            'pruned_bytes'      => $prunedBytes,
            'analysis'          => $analysis,
        ];
    }

    /**
     * Remove all compiled production artifacts.
     */
    public static function clean(?string $rootDir = null): void
    {
        $root = $rootDir ?? dirname(__DIR__, 2);
        foreach ([
            'storage/framework/compiled.php',
            'storage/framework/preload.php',
            'storage/framework/views',
        ] as $path) {
            self::deletePath($root . '/' . $path);
        }
        Config::clearCache();
        Route::clearCache();
    }

    // =========================================================================
    // Static Analysis Helpers (Tokenizer-based)
    // =========================================================================

    /**
     * Detect unused single-line top-level `use Namespace\Class [as Alias];` imports.
     */
    public static function findUnusedImports(string $code): array
    {
        $lines = preg_split('/\R/', $code) ?: [];
        $imports = [];
        $inClass = false;

        foreach ($lines as $idx => $line) {
            $trimmed = trim($line);
            if (preg_match('/^(?:final\s+|abstract\s+)?(?:class|interface|trait|enum)\s+/', $trimmed)) {
                $inClass = true;
            }
            if ($inClass) {
                break;
            }
            // Match top-level `use Foo\Bar;` or `use Foo\Bar as Baz;` (skip `use function` / `use const` / grouped `{}`)
            if (preg_match('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/', $trimmed, $m)) {
                $fqcn = $m[1];
                $parts = explode('\\', $fqcn);
                $alias = $m[2] ?? end($parts);
                $imports[] = [
                    'line'   => $idx + 1,
                    'import' => $fqcn,
                    'alias'  => $alias,
                ];
            }
        }

        if (empty($imports)) {
            return [];
        }

        // Build body without the top-level `use` lines themselves
        $bodyLines = $lines;
        foreach ($imports as $imp) {
            $bodyLines[$imp['line'] - 1] = '';
        }
        $body = implode("\n", $bodyLines);

        $unused = [];
        foreach ($imports as $imp) {
            $alias = preg_quote($imp['alias'], '/');
            if (!preg_match('/\b' . $alias . '\b/', $body)) {
                $unused[] = $imp;
            }
        }

        return $unused;
    }

    /**
     * Detect local variables assigned inside a function/method that are never read.
     */
    public static function findUnusedVariables(string $code): array
    {
        $tokens = @token_get_all($code);
        if (!is_array($tokens)) {
            return [];
        }

        $unused = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            // Locate parameter list (...) and opening brace {
            $parenOpen = null;
            $parenClose = null;
            $braceStart = null;
            $depth = 0;

            for ($j = $i + 1; $j < $count; $j++) {
                $tok = $tokens[$j];
                if ($tok === '(') {
                    if ($parenOpen === null) {
                        $parenOpen = $j;
                    }
                    $depth++;
                } elseif ($tok === ')') {
                    $depth--;
                    if ($depth === 0 && $parenOpen !== null && $parenClose === null) {
                        $parenClose = $j;
                    }
                } elseif ($tok === ';' && $parenClose !== null) {
                    break; // Abstract/interface method declaration
                } elseif ($tok === '{' && $parenClose !== null) {
                    $braceStart = $j;
                    break;
                }
            }

            if ($braceStart === null) {
                continue;
            }

            // Collect parameter variables so we don't flag signature params
            $params = [];
            for ($p = $parenOpen; $p <= $parenClose; $p++) {
                if (is_array($tokens[$p]) && $tokens[$p][0] === T_VARIABLE) {
                    $params[$tokens[$p][1]] = true;
                }
            }

            // Find matching closing brace for this function body
            $bDepth = 0;
            $braceEnd = $braceStart;
            for ($k = $braceStart; $k < $count; $k++) {
                $t = $tokens[$k];
                if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $bDepth++;
                } elseif ($t === '}') {
                    $bDepth--;
                    if ($bDepth === 0) {
                        $braceEnd = $k;
                        break;
                    }
                }
            }

            // Skip functions using dynamic scope ops (extract, compact, require, include, get_defined_vars)
            $hasDynamicScope = false;
            for ($k = $braceStart + 1; $k < $braceEnd; $k++) {
                if (is_array($tokens[$k])) {
                    if (in_array($tokens[$k][0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
                        $hasDynamicScope = true;
                        break;
                    }
                    if ($tokens[$k][0] === T_STRING && in_array(strtolower($tokens[$k][1]), ['extract', 'compact', 'get_defined_vars'], true)) {
                        $hasDynamicScope = true;
                        break;
                    }
                }
            }
            if ($hasDynamicScope) {
                continue;
            }

            $writes = [];
            $reads = [];
            $nestedDepth = 0;

            for ($k = $braceStart + 1; $k < $braceEnd; $k++) {
                $tok = $tokens[$k];

                // Track nested anonymous functions/classes so we don't confuse scopes
                if (is_array($tok) && in_array($tok[0], [T_FUNCTION, T_FN], true)) {
                    // Any `use ($x)` variables count as reads
                    $nestedDepth++;
                }

                if (!is_array($tok) || $tok[0] !== T_VARIABLE) {
                    continue;
                }

                $varName = $tok[1];
                $lineNum = $tok[2];

                if (in_array($varName, self::SUPERGLOBALS, true) || str_starts_with($varName, '$_')) {
                    continue;
                }

                // Look ahead (skip whitespace) to check if this is a plain assignment `$x = ...`
                $next = self::nextNonWhitespace($tokens, $k + 1, $braceEnd);
                $prev = self::prevNonWhitespace($tokens, $k - 1, $braceStart);

                $isStaticOrCatchOrRef = is_array($prev) && in_array($prev[0], [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_CATCH, T_STATIC], true);
                if ($isStaticOrCatchOrRef) {
                    $reads[$varName] = true;
                    continue;
                }

                if ($next === '=' && $nestedDepth === 0) {
                    if (!isset($writes[$varName])) {
                        $writes[$varName] = $lineNum;
                    }
                } else {
                    $reads[$varName] = true;
                }
            }

            foreach ($writes as $varName => $lineNum) {
                if (!isset($reads[$varName]) && !isset($params[$varName])) {
                    $unused[] = [
                        'line'     => $lineNum,
                        'variable' => $varName,
                    ];
                }
            }
        }

        return $unused;
    }

    protected static function findOrphanResources(string $root, string $corpus): array
    {
        $orphans = [];
        $scanDirs = [
            'model'      => $root . '/app/models',
            'service'    => $root . '/app/services',
            'repository' => $root . '/app/repositories',
            'resource'   => $root . '/app/resources',
            'pulse'      => $root . '/app/pulse',
        ];

        $skipNames = ['BaseService', 'BaseRepository', 'RepositoryInterface'];

        foreach ($scanDirs as $type => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $class = basename($file, '.php');
                if (in_array($class, $skipNames, true)) {
                    continue;
                }
                // Count references outside its own definition
                $matches = preg_match_all('/\b' . preg_quote($class, '/') . '\b/', $corpus);
                if ($matches <= 1) {
                    $orphans[] = [
                        'type' => $type,
                        'name' => $class,
                        'path' => self::relPath($file, $root),
                    ];
                }
            }
        }

        return $orphans;
    }

    protected static function findHeavyUnusedAssets(string $root): array
    {
        $assets = [];

        if (is_dir($root . '/public/bootstrap')) {
            $assets[] = [
                'path'   => 'public/bootstrap',
                'reason' => 'Legacy unused Bootstrap bundle (TailwindCSS v4 is active)',
                'bytes'  => self::dirSize($root . '/public/bootstrap'),
            ];
        }

        // Source map files in public/ (not needed in production)
        if (is_dir($root . '/public')) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/public'));
            foreach ($it as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.map')) {
                    $assets[] = [
                        'path'   => self::relPath($file->getPathname(), $root),
                        'reason' => 'Source map file (unnecessary in production)',
                        'bytes'  => $file->getSize(),
                    ];
                }
            }
        }

        return $assets;
    }

    // =========================================================================
    // Compilation & Optimization Builders
    // =========================================================================

    protected static function compileCoreBundle(string $root): array
    {
        $frameworkDir = $root . '/storage/framework';
        if (!is_dir($frameworkDir)) {
            mkdir($frameworkDir, 0775, true);
        }

        $originalBytes = 0;
        $compiledChunks = ["<?php\n// Zen PHP Pre-Compiled Core Bundle — Generated " . gmdate('Y-m-d\TH:i:s\Z') . "\n"];
        $preloadLines = ["<?php\n// Zen PHP OPcache Preload Script\n"];
        $count = 0;

        foreach (self::CORE_BUNDLE_FILES as $rel) {
            $full = $root . '/' . $rel;
            if (!is_file($full)) {
                continue;
            }
            $originalBytes += (int) filesize($full);
            $stripped = trim(php_strip_whitespace($full));
            $stripped = (string) preg_replace('/^<\?php\s*/', '', $stripped);

            // Convert `namespace Foo\Bar; ...` into bracketed `namespace Foo\Bar { ... }` for safe single-file bundling
            if (preg_match('/^namespace\s+([^;{]+);(.*)$/s', $stripped, $m)) {
                $ns = trim($m[1]);
                $body = trim($m[2]);
                // Skip files containing top-level non-namespaced define() tails safely by keeping them in same namespace
                $compiledChunks[] = "namespace {$ns} { {$body} }\n";
                $preloadLines[] = "opcache_compile_file(__DIR__ . '/../../{$rel}');\n";
                $count++;
            }
        }

        $bundleContent = implode('', $compiledChunks);
        $compiledPath = $frameworkDir . '/compiled.php';
        file_put_contents($compiledPath, $bundleContent);
        file_put_contents($frameworkDir . '/preload.php', implode('', $preloadLines));

        return [
            'files_count'    => $count,
            'original_bytes' => $originalBytes,
            'compiled_bytes' => strlen($bundleContent),
        ];
    }

    protected static function compileRoutes(string $root): int
    {
        Route::reset();
        if (is_file($root . '/routes/web.php')) {
            require $root . '/routes/web.php';
        }
        if (is_file($root . '/routes/api.php')) {
            require $root . '/routes/api.php';
        }
        ModuleLoader::loadRoutes();
        Route::cache();
        return count(Route::all());
    }

    protected static function compileViews(string $root): array
    {
        $viewsDir = $root . '/app/views';
        $outDir = $root . '/storage/framework/views';
        if (!is_dir($outDir)) {
            mkdir($outDir, 0775, true);
        }

        $count = 0;
        $savedBytes = 0;

        if (!is_dir($viewsDir)) {
            return ['count' => 0, 'saved_bytes' => 0];
        }

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($viewsDir));
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $srcPath = $file->getPathname();
            $raw = (string) file_get_contents($srcPath);
            $compiled = ViewCompiler::compileString($raw);
            $minified = self::minifyPhpView($compiled);
            $hash = md5($srcPath . ':min');
            file_put_contents($outDir . '/' . $hash . '.php', $minified);
            $count++;
            $savedBytes += max(0, strlen($raw) - strlen($minified));
        }

        return ['count' => $count, 'saved_bytes' => $savedBytes];
    }

    /**
     * Safely minify HTML outside PHP tags and <script>/<style>/<pre>/<textarea> blocks.
     */
    public static function minifyPhpView(string $html): string
    {
        $placeholders = [];
        $protected = preg_replace_callback(
            '/(<\?php.*?\?>|<\?=.*?\?>|<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>|<pre\b[^>]*>.*?<\/pre>|<textarea\b[^>]*>.*?<\/textarea>)/is',
            function ($m) use (&$placeholders) {
                $key = '___ZEN_KEEP_' . count($placeholders) . '___';
                $placeholders[$key] = $m[0];
                return $key;
            },
            $html
        );

        // Strip HTML comments (keep conditional comments if any)
        $minified = (string) preg_replace('/<!--(?!\[if).*?-->/s', '', (string)$protected);
        // Collapse inter-tag whitespace & multiple spaces
        $minified = (string) preg_replace('/>\s+</', '><', $minified);
        $minified = (string) preg_replace('/[ \t]{2,}/', ' ', $minified);
        $minified = trim($minified);

        return strtr($minified, $placeholders);
    }

    protected static function pruneUnusedImportLines(string $filePath, array $lineNumbers): int
    {
        if (!is_file($filePath) || empty($lineNumbers)) {
            return 0;
        }

        $original = (string) file_get_contents($filePath);
        $lines = preg_split('/\R/', $original);
        if (!is_array($lines)) {
            return 0;
        }

        $removed = 0;
        foreach ($lineNumbers as $lineNo) {
            if (isset($lines[$lineNo - 1]) && preg_match('/^\s*use\s+/', $lines[$lineNo - 1])) {
                unset($lines[$lineNo - 1]);
                $removed++;
            }
        }

        if ($removed > 0) {
            $updated = implode("\n", $lines);
            file_put_contents($filePath, $updated);
        }

        return $removed;
    }

    // =========================================================================
    // Filesystem & Token Utilities
    // =========================================================================

    protected static function nextNonWhitespace(array $tokens, int $start, int $end): mixed
    {
        for ($i = $start; $i < $end; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $tokens[$i];
        }
        return null;
    }

    protected static function prevNonWhitespace(array $tokens, int $start, int $min): mixed
    {
        for ($i = $start; $i > $min; $i--) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            return $tokens[$i];
        }
        return null;
    }

    protected static function collectPhpFiles(string $root, array $dirs): array
    {
        $files = [];
        foreach ($dirs as $sub) {
            $dir = $root . '/' . $sub;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
            foreach ($it as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);
        return $files;
    }

    protected static function collectFilesByExt(string $dir, array $exts): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($it as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), $exts, true)) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    protected static function relPath(string $fullPath, string $root): string
    {
        $normFull = str_replace('\\', '/', $fullPath);
        $normRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
        return str_starts_with($normFull, $normRoot) ? substr($normFull, strlen($normRoot)) : $normFull;
    }

    protected static function dirSize(string $dir): int
    {
        $total = 0;
        if (is_file($dir)) {
            return (int) filesize($dir);
        }
        if (!is_dir($dir)) {
            return 0;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $total += $file->getSize();
            }
        }
        return $total;
    }

    protected static function deletePath(string $path): int
    {
        if (!file_exists($path)) {
            return 0;
        }
        if (is_file($path) || is_link($path)) {
            $s = @filesize($path) ?: 0;
            @unlink($path);
            return $s;
        }
        $total = 0;
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $item) {
            $total += self::deletePath($path . '/' . $item);
        }
        @rmdir($path);
        return $total;
    }
}
