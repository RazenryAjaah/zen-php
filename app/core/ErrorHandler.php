<?php

namespace App\Core;

use App\Core\Exceptions\HttpException;
use Throwable;

class ErrorHandler
{
    public static function register(): void
    {
        error_reporting(E_ALL);
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
    }

    public static function handleError($level, $message, $file = '', $line = 0): bool
    {
        if (error_reporting() & $level) {
            throw new \ErrorException($message, 0, $level, $file, $line);
        }
        return false;
    }

    public static function handleException(Throwable $e): void
    {
        $statusCode = $e instanceof HttpException ? $e->getStatusCode() : 500;
        $hint = self::suggestHint($e);

        Log::error($e->getMessage(), [
            'exception' => get_class($e),
            'status'    => $statusCode,
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);

        if (php_sapi_name() === 'cli') {
            echo "\n\033[31m[ERROR {$statusCode}] " . get_class($e) . ": " . $e->getMessage() . "\033[0m\n";
            if ($hint) {
                echo "\033[33m[HINT] {$hint}\033[0m\n";
            }
            echo "File: " . $e->getFile() . " (Line " . $e->getLine() . ")\n\n";
            echo "Stack trace:\n" . $e->getTraceAsString() . "\n";
            exit(1);
        }

        if (!headers_sent()) {
            http_response_code($statusCode);
            if ($e instanceof HttpException) {
                foreach ($e->getHeaders() as $k => $v) {
                    header("{$k}: {$v}");
                }
            }
        }

        $isDebug = (bool) Config::get('debug', false);
        $request = Request::capture();

        // Automatically render standardized JSON envelope for API / Accept: application/json requests
        if ($request->wantsJson() || $request->isJson()) {
            $errorCode = $e instanceof HttpException
                ? $e->getErrorCode()
                : HttpException::defaultErrorCode($statusCode);
            $errors = $e instanceof \App\Core\Exceptions\ValidationException ? $e->errors() : null;
            $meta = [];
            if ($isDebug) {
                $meta['debug'] = array_filter([
                    'exception' => get_class($e),
                    'file'      => $e->getFile(),
                    'line'      => $e->getLine(),
                    'hint'      => $hint,
                ], static fn($v) => $v !== null);
            }

            $headers = $e instanceof HttpException ? $e->getHeaders() : [];
            $message = ($isDebug || $statusCode < 500) ? $e->getMessage() : 'Internal Server Error';
            Response::apiError($message, $statusCode, $errorCode, $errors, $meta, $headers)->send();
            exit;
        }

        if (!$isDebug) {
            if (!headers_sent()) {
                header('Content-Type: text/html; charset=UTF-8');
            }
            $errorView = dirname(__DIR__) . "/views/errors/{$statusCode}.php";
            if (!file_exists($errorView)) {
                $errorView = dirname(__DIR__) . '/views/errors/500.php';
            }
            if (file_exists($errorView)) {
                $exception = null;
                require $errorView;
            } else {
                echo '<h1>' . $statusCode . ' ' . htmlspecialchars(HttpException::defaultMessage($statusCode), ENT_QUOTES, 'UTF-8') . '</h1>';
            }
            exit;
        }

        // Interactive Developer Debug Page with Beginner-Friendly Smart Hint
        $class = htmlspecialchars(get_class($e), ENT_QUOTES, 'UTF-8');
        $message = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        $file = htmlspecialchars($e->getFile(), ENT_QUOTES, 'UTF-8');
        $line = $e->getLine();
        $trace = $e->getTrace();
        $snippet = self::getCodeSnippet($e->getFile(), $line);

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>' . $statusCode . ' | ' . $class . '</title><style>';
        echo 'body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0f172a;color:#f8fafc;padding:2rem;}';
        echo '.container{max-width:1100px;margin:0 auto;background:#1e293b;border-radius:14px;box-shadow:0 20px 25px -5px rgba(0,0,0,0.5);overflow:hidden;border:1px solid #334155;}';
        echo '.header{padding:2rem;background:#1e293b;border-bottom:1px solid #334155;}';
        echo '.badge{display:inline-block;padding:0.25rem 0.75rem;background:#ef4444;color:#fff;font-weight:700;font-size:0.75rem;border-radius:9999px;margin-bottom:0.75rem;text-transform:uppercase;}';
        echo '.title{font-size:1.5rem;font-weight:800;color:#f8fafc;margin:0 0 0.5rem 0;}';
        echo '.file-info{font-family:monospace;color:#94a3b8;font-size:0.9rem;}';
        echo '.hint{margin-top:1rem;padding:0.85rem 1.1rem;background:rgba(56,189,248,0.12);border:1px solid rgba(56,189,248,0.35);border-radius:8px;color:#7dd3fc;font-size:0.9rem;}';
        echo '.code-box{background:#090d16;padding:1.5rem;overflow-x:auto;font-family:monospace;font-size:0.9rem;line-height:1.6;}';
        echo '.code-line{display:flex;padding:0.1rem 0;}';
        echo '.code-line.active{background:rgba(239,68,68,0.25);border-left:4px solid #ef4444;font-weight:bold;}';
        echo '.line-num{width:50px;color:#64748b;text-align:right;padding-right:1rem;user-select:none;}';
        echo '.line-code{color:#e2e8f0;white-space:pre;}';
        echo '.trace-box{padding:2rem;background:#1e293b;}';
        echo '.trace-title{font-size:1.1rem;font-weight:700;margin-bottom:1rem;color:#cbd5e1;}';
        echo '.trace-item{padding:0.75rem 1rem;background:#0f172a;border-radius:6px;margin-bottom:0.5rem;font-family:monospace;font-size:0.85rem;color:#94a3b8;border:1px solid #334155;}';
        echo '.trace-func{color:#38bdf8;font-weight:bold;}';
        echo '</style></head><body><div class="container"><div class="header">';
        echo '<span class="badge">HTTP ' . $statusCode . ' &bull; ' . $class . '</span>';
        echo '<h1 class="title">' . $message . '</h1>';
        echo '<div class="file-info">In <strong>' . $file . '</strong> at line <strong>' . $line . '</strong></div>';
        if ($hint) {
            echo '<div class="hint">💡 <strong>Zen Hint:</strong> ' . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') . '</div>';
        }
        echo '</div>';

        if (!empty($snippet)) {
            echo '<div class="code-box">';
            foreach ($snippet as $lNum => $lCode) {
                $isActive = ($lNum === $line) ? ' active' : '';
                echo '<div class="code-line' . $isActive . '">';
                echo '<span class="line-num">' . $lNum . '</span>';
                echo '<span class="line-code">' . htmlspecialchars($lCode, ENT_QUOTES, 'UTF-8') . '</span>';
                echo '</div>';
            }
            echo '</div>';
        }

        echo '<div class="trace-box"><div class="trace-title">Stack Trace</div>';
        foreach ($trace as $i => $item) {
            $f = htmlspecialchars((string)($item['file'] ?? 'internal'), ENT_QUOTES, 'UTF-8');
            $l = (int)($item['line'] ?? 0);
            $fn = htmlspecialchars(($item['class'] ?? '') . ($item['type'] ?? '') . ($item['function'] ?? ''), ENT_QUOTES, 'UTF-8');
            echo '<div class="trace-item">#' . $i . ' <span class="trace-func">' . $fn . '</span> at ' . $f . ':' . $l . '</div>';
        }
        echo '</div></div></body></html>';
        exit;
    }

    /**
     * Beginner-friendly actionable error hints.
     */
    public static function suggestHint(Throwable $e): ?string
    {
        if ($e instanceof HttpException && $e->getHint()) {
            return $e->getHint();
        }

        $msg = $e->getMessage();

        if (str_contains($msg, 'APP_KEY')) {
            return 'Jalankan `php zen key:generate` untuk membuat kunci enkripsi 32-byte di file .env Anda.';
        }
        if (str_contains($msg, 'no such table') || str_contains($msg, "doesn't exist")) {
            return 'Tabel database belum dibuat. Jalankan `php zen migrate` (dan `php zen db:seed` jika perlu data awal).';
        }
        if (str_contains($msg, 'Connection refused') || str_contains($msg, 'SQLSTATE[HY000] [2002]')) {
            return 'Server database tidak aktif. Untuk pemula, gunakan `DB_CONNECTION=sqlite` di .env atau jalankan `docker compose --profile mysql up -d`.';
        }
        if (str_contains($msg, 'View file') && str_contains($msg, 'not found')) {
            return 'Pastikan file view berada di folder `app/views/` dan gunakan dot-notation (mis. `home.index` -> `app/views/home/index.php`).';
        }
        if (str_contains($msg, 'Zen Pulse component')) {
            return 'Buat komponen baru dengan `php zen make:pulse NamaKomponen` atau cek namespace di `app/pulse/`.';
        }
        if (str_contains($msg, 'unauthorized') || str_contains($msg, 'Access denied')) {
            return 'Periksa definisi `Gate::define(...)` atau Policy Anda, dan pastikan user sudah login.';
        }

        return null;
    }

    private static function getCodeSnippet(string $filePath, int $line, int $padding = 6): array
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return [];
        }

        $lines = file($filePath);
        if (!is_array($lines)) {
            return [];
        }

        $start = max(0, $line - $padding - 1);
        $length = ($line + $padding) - $start;

        $slice = array_slice($lines, $start, $length, true);
        $result = [];
        foreach ($slice as $idx => $code) {
            $result[$idx + 1] = rtrim($code);
        }
        return $result;
    }
}
