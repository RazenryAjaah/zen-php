<?php

/**
 * Zen PHP Framework — Global Helper Functions
 */

use App\Core\App;
use App\Core\Benchmark;
use App\Core\Config;
use App\Core\Container;
use App\Core\Cookie;
use App\Core\Crypt;
use App\Core\Exceptions\HttpException;
use App\Core\FileManager;
use App\Core\Hash;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Core\Route;
use App\Core\Session;
use App\Core\Storage;
use App\Core\Str;
use App\Core\Stringable;
use App\Core\UploadedFile;
use App\Core\ZenPulseComponent;

if (!function_exists('app')) {
    /**
     * Access the Zen IoC Container or auto-wire/resolve a class/interface:
     *   app()->bind(PaymentInterface::class, MidtransPayment::class);
     *   $svc = app(ProductService::class);
     */
    function app(?string $abstract = null, array $parameters = []): mixed
    {
        $container = Container::getInstance();
        if ($abstract === null) {
            return $container;
        }
        return $container->make($abstract, $parameters);
    }
}

if (!function_exists('e')) {
    /**
     * Escape HTML entities safely for PHP templates.
     */
    function e(mixed $value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        $val = getenv($key);
        if ($val === false) {
            return $default;
        }
        return match (strtolower($val)) {
            'true', '(true)'   => true,
            'false', '(false)' => false,
            'null', '(null)'   => null,
            default            => $val,
        };
    }
}

if (!function_exists('config')) {
    function config(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return Config::all();
        }
        return Config::get($key, $default);
    }
}

if (!function_exists('abort')) {
    function abort(int $code, string $message = '', array $headers = []): never
    {
        throw new HttpException($code, $message, $headers);
    }
}

if (!function_exists('logger')) {
    function logger(?string $message = null, array $context = []): void
    {
        if ($message !== null) {
            Log::info($message, $context);
        }
    }
}

if (!function_exists('baseUrl')) {
    function baseUrl(?string $url = null): string
    {
        $envBase = getenv('BASE_URL');
        if ($envBase !== false && trim($envBase) !== '') {
            $base_url = rtrim(trim($envBase), '/');
        } else {
            $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
            $rawHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
            // Sanitize host against Host Header Injection
            $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $rawHost) ?: 'localhost';
            $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
            $dir = str_replace('\\', '/', dirname($scriptName));
            $dir = ($dir === '/' || $dir === '.') ? '' : $dir;
            $base_url = rtrim($protocol . $host . $dir, '/');
        }

        if ($url !== null && $url !== '') {
            return $base_url . '/' . ltrim($url, '/');
        }

        return $base_url;
    }
}

if (!function_exists('adminUrl')) {
    function adminUrl(string $path = ''): string
    {
        return baseUrl('storage/images/' . ltrim($path, '/'));
    }
}

if (!function_exists('baseImageUrl')) {
    function baseImageUrl(string $path = ''): string
    {
        return baseUrl('storage/images/' . ltrim($path, '/'));
    }
}

if (!function_exists('imageUrl')) {
    function imageUrl(string $path = ''): string
    {
        return 'storage/images/' . ltrim($path, '/');
    }
}

if (!function_exists('route')) {
    function route(string $name, array $params = []): string
    {
        return Route::getUrl($name, $params);
    }
}

if (!function_exists('views')) {
    function views(?string $url = null): string
    {
        return baseUrl('app/views/' . ($url ? ltrim($url, '/') . '.php' : ''));
    }
}

if (!function_exists('view')) {
    /**
     * Render a PHP view template. Pass $layout (e.g. 'main') to wrap inside a layout, or null for raw view.
     */
    function view(string $view, array $data = [], ?string $layout = null): void
    {
        if ($layout !== null && $layout !== '') {
            App::Layout($layout, $view, $data);
            return;
        }
        App::View($view, $data);
    }
}

if (!function_exists('pulse')) {
    /**
     * Render a Zen Pulse interactive component inline inside any PHP/Blade view (supports props & slot).
     */
    function pulse(string $component, array $params = [], string $slot = ''): string
    {
        return ZenPulseComponent::renderComponent($component, $params, $slot);
    }
}

// Register Inertia class aliases for Laravel compatibility
if (class_exists('App\Core\Inertia')) {
    if (!class_exists('Inertia\Inertia', false)) {
        class_alias(\App\Core\Inertia::class, 'Inertia\Inertia');
    }
    if (!class_exists('Inertia', false)) {
        class_alias(\App\Core\Inertia::class, 'Inertia');
    }
}

if (!function_exists('react')) {
    /**
     * Render a React 18 / Inertia SPA component
     */
    function react(string $component, array $props = [], string $layout = 'app'): void
    {
        \App\Core\Inertia::render($component, $props, $layout);
    }
}

if (!function_exists('inertia')) {
    /**
     * Render an Inertia.js React SPA component
     */
    function inertia(?string $component = null, array $props = [], string $layout = 'app'): mixed
    {
        if ($component === null) {
            return new \App\Core\Inertia();
        }
        \App\Core\Inertia::render($component, $props, $layout);
        return null;
    }
}

if (!function_exists('response')) {
    /**
     * Create a server HTTP Response builder instance.
     */
    function response(mixed $content = '', int $status = 200, array $headers = []): Response
    {
        return new Response($content, $status, $headers);
    }
}

if (!function_exists('jsonResponse')) {
    /**
     * Return a JSON HTTP response.
     */
    function jsonResponse(mixed $data = [], int $status = 200, array $headers = []): string
    {
        return (new Response())->json($data, $status, $headers);
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
    }
}

if (!function_exists('hash_make')) {
    function hash_make(string $value, array $options = []): string
    {
        return Hash::make($value, $options);
    }
}

if (!function_exists('hash_check')) {
    function hash_check(string $value, string $hashedValue): bool
    {
        return Hash::check($value, $hashedValue);
    }
}

if (!function_exists('crypt_encrypt')) {
    function crypt_encrypt(string $value): string
    {
        return Crypt::encrypt($value);
    }
}

if (!function_exists('crypt_decrypt')) {
    function crypt_decrypt(string $payload): string
    {
        return Crypt::decrypt($payload);
    }
}

if (!function_exists('execution_time')) {
    function execution_time(int $decimals = 4): float
    {
        return Benchmark::elapsed($decimals);
    }
}

if (!function_exists('memory_peak')) {
    function memory_peak(): string
    {
        return Benchmark::memory();
    }
}

if (!function_exists('request')) {
    function request(?string $key = null, mixed $default = null): mixed
    {
        $req = Request::capture();
        if ($key === null) {
            return $req;
        }
        return $req->input($key, $default);
    }
}

if (!function_exists('gate')) {
    /**
     * Access Gate authorization instance
     */
    function gate(mixed $user = null): \App\Core\Gate
    {
        return func_num_args() > 0 ? \App\Core\Gate::forUser($user) : new \App\Core\Gate();
    }
}

if (!function_exists('authorize')) {
    /**
     * Authorize an ability or throw HTTP 403 AuthorizationException
     */
    function authorize(string $ability, mixed $params = null): bool
    {
        return (new \App\Core\Gate())->authorize($ability, $params);
    }
}

if (!function_exists('auth')) {
    /**
     * Access Auth manager instance for a specific guard
     */
    function auth(?string $guard = null): \App\Core\Auth
    {
        return \App\Core\Auth::guard($guard);
    }
}

if (!function_exists('http')) {
    /**
     * Access Fluent Outbound HTTP Client instance
     */
    function http(): \App\Core\Http
    {
        return new \App\Core\Http();
    }
}

if (!function_exists('str')) {
    /**
     * Fluent Str helper: str('Hello World')->slug()
     */
    function str(?string $string = null): Str|Stringable
    {
        if ($string === null) {
            return new Str();
        }
        return Str::of($string);
    }
}

// =============================================================================
// File Management & Everyday Developer Helpers
// =============================================================================

if (!function_exists('storage')) {
    /**
     * Access Storage disk fluently: storage('public')->put('a.txt', 'hi')
     */
    function storage(string $disk = 'public'): Storage
    {
        return Storage::disk($disk);
    }
}

if (!function_exists('file_upload')) {
    /**
     * Upload a file from Request field name or UploadedFile instance in 1 line.
     */
    function file_upload(string|UploadedFile $file, string $folder = '', array $options = []): ?array
    {
        $uploaded = is_string($file) ? Request::capture()->file($file) : $file;
        if (!$uploaded) {
            return null;
        }
        return FileManager::upload($uploaded, $folder, $options);
    }
}

if (!function_exists('file_list')) {
    /**
     * List, filter, search, and sort managed files.
     */
    function file_list(array $options = []): array
    {
        return FileManager::list($options);
    }
}

if (!function_exists('file_url')) {
    /**
     * Get URL to view/display a stored file.
     */
    function file_url(string $path, string $disk = 'public'): string
    {
        return FileManager::url($path, $disk);
    }
}

if (!function_exists('file_download_url')) {
    /**
     * Get direct download URL for a stored file.
     */
    function file_download_url(string $path, string $disk = 'public'): string
    {
        return FileManager::downloadUrl($path, $disk);
    }
}

if (!function_exists('file_download')) {
    /**
     * Stream a file as an attachment download response.
     */
    function file_download(string $path, ?string $name = null, string $disk = 'public'): void
    {
        Storage::disk($disk)->download($path, $name);
    }
}

if (!function_exists('file_preview')) {
    /**
     * Render smart HTML preview (<img>, <video>, <audio>, or downloadable file badge).
     */
    function file_preview(string $path, array $attrs = [], string $disk = 'public'): string
    {
        return FileManager::previewHtml($path, $attrs, $disk);
    }
}

if (!function_exists('file_delete')) {
    /**
     * Delete a stored file or folder safely.
     */
    function file_delete(string $path, string $disk = 'public'): bool
    {
        return FileManager::delete($path, $disk);
    }
}

if (!function_exists('flash')) {
    /**
     * Set or read-and-clear a one-time session flash message (e.g. flash('success', 'Saved!')).
     */
    function flash(string $key, ?string $message = null): ?string
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_start();
        }
        if ($message !== null) {
            $_SESSION[$key] = $message;
            return $message;
        }
        $val = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]);
        return is_string($val) ? $val : null;
    }
}

if (!function_exists('old')) {
    /**
     * Retrieve previous input value for repopulating forms.
     */
    function old(string $key, mixed $default = ''): mixed
    {
        return $_POST[$key] ?? $_SESSION['_old'][$key] ?? $default;
    }
}

if (!function_exists('class_list')) {
    /**
     * Build conditional CSS class string (powers `@class(['p-4', 'bg-sky-500' => $active])`).
     */
    function class_list(array $classes): string
    {
        $result = [];
        foreach ($classes as $key => $value) {
            if (is_int($key)) {
                if (is_string($value) && trim($value) !== '') {
                    $result[] = trim($value);
                }
            } elseif ($value) {
                $result[] = trim((string)$key);
            }
        }
        return implode(' ', $result);
    }
}

if (!function_exists('cookie')) {
    /**
     * Read an encrypted cookie (`cookie('theme')`) or set one (`cookie('theme', 'dark', 60)`).
     */
    function cookie(string $name, ?string $value = null, int $minutes = 60, bool $encrypt = true): mixed
    {
        if (func_num_args() === 1) {
            return Cookie::get($name, null, $encrypt);
        }
        return Cookie::set($name, (string)$value, $minutes, $encrypt);
    }
}

if (!function_exists('session')) {
    /**
     * Read (`session('user_id')`) or write (`session(['key' => 'val'])`) session values cleanly.
     */
    function session(string|array|null $key = null, mixed $default = null): mixed
    {
        Session::start();
        if ($key === null) {
            return $_SESSION ?? [];
        }
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                Session::put((string)$k, $v);
            }
            return null;
        }
        return Session::get($key, $default);
    }
}
