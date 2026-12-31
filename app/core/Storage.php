<?php

namespace App\Core;

class Storage
{
    protected string $selectedDisk;

    public function __construct(string $disk = 'public')
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $disk)) {
            throw new \InvalidArgumentException("Invalid storage disk name: {$disk}");
        }
        $this->selectedDisk = $disk;
    }

    public static function disk(string $name = 'public'): static
    {
        return new static($name);
    }

    public function getBasePath(): string
    {
        $baseDir = dirname(__DIR__, 2);
        return match ($this->selectedDisk) {
            'public'           => $baseDir . '/public/uploads',
            'local', 'private' => $baseDir . '/storage/app',
            's3', 'cloud'      => $baseDir . '/storage/app/cloud',
            default            => $baseDir . '/storage/app/' . $this->selectedDisk,
        };
    }

    /**
     * Resolve and strictly confine a relative path inside the disk's base directory.
     */
    protected function resolveSafePath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('Invalid path: null byte detected.');
        }

        $normalized = str_replace('\\', '/', $path);
        $segments = array_filter(explode('/', $normalized), fn($s) => $s !== '' && $s !== '.');

        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new \InvalidArgumentException("Path traversal detected in storage path: {$path}");
            }
        }

        $basePath = $this->getBasePath();
        if (!is_dir($basePath)) {
            mkdir($basePath, 0775, true);
        }

        $realBase = realpath($basePath);
        if ($realBase === false) {
            throw new \RuntimeException("Storage base path could not be resolved: {$basePath}");
        }

        $relative = implode('/', $segments);
        $fullPath = $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        // If target already exists, verify its canonical realpath stays inside $realBase (blocks symlink escapes)
        if (file_exists($fullPath)) {
            $realTarget = realpath($fullPath);
            $basePrefix = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($realTarget === false || ($realTarget !== $realBase && !str_starts_with($realTarget, $basePrefix))) {
                throw new \InvalidArgumentException("Storage path escapes base directory: {$path}");
            }
            return $realTarget;
        }

        return $fullPath;
    }

    public function put(string $path, string $contents): bool
    {
        $fullPath = $this->resolveSafePath($path);
        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        return file_put_contents($fullPath, $contents, LOCK_EX) !== false;
    }

    public function get(string $path): ?string
    {
        $fullPath = $this->resolveSafePath($path);
        if (is_file($fullPath) && is_readable($fullPath)) {
            $contents = file_get_contents($fullPath);
            return $contents === false ? null : $contents;
        }
        return null;
    }

    public function exists(string $path): bool
    {
        return file_exists($this->resolveSafePath($path));
    }

    public function delete(string $path): bool
    {
        $fullPath = $this->resolveSafePath($path);
        if (is_file($fullPath)) {
            return @unlink($fullPath);
        }
        return false;
    }

    public function url(string $path): string
    {
        $clean = ltrim(str_replace('\\', '/', $path), '/');
        if ($this->selectedDisk === 'public') {
            return baseUrl('uploads/' . $clean);
        }
        return baseUrl('storage/' . $this->selectedDisk . '/' . $clean);
    }

    public function temporaryUrl(string $path, int $expirationInSeconds = 1800): string
    {
        $this->resolveSafePath($path);
        $expires = time() + $expirationInSeconds;
        $signature = Crypt::sign($this->selectedDisk . '|' . ltrim($path, '/') . '|' . $expires, 'zen-storage-url');
        return $this->url($path) . '?expires=' . $expires . '&signature=' . $signature;
    }

    public function verifyTemporaryUrl(string $path, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }
        return Crypt::verifySignature(
            $this->selectedDisk . '|' . ltrim($path, '/') . '|' . $expires,
            $signature,
            'zen-storage-url'
        );
    }

    public function size(string $path): int
    {
        $fullPath = $this->resolveSafePath($path);
        return is_file($fullPath) ? (int) filesize($fullPath) : 0;
    }

    public function mimeType(string $path): string
    {
        $fullPath = $this->resolveSafePath($path);
        if (is_file($fullPath) && function_exists('mime_content_type')) {
            return mime_content_type($fullPath) ?: 'application/octet-stream';
        }
        return 'application/octet-stream';
    }

    public function lastModified(string $path): int
    {
        $fullPath = $this->resolveSafePath($path);
        return is_file($fullPath) ? (int) filemtime($fullPath) : 0;
    }

    public function makeDirectory(string $path): bool
    {
        $fullPath = $this->resolveSafePath($path);
        if (is_dir($fullPath)) {
            return true;
        }
        return mkdir($fullPath, 0775, true);
    }

    public function deleteDirectory(string $path): bool
    {
        $fullPath = $this->resolveSafePath($path);
        $realBase = realpath($this->getBasePath());
        if ($fullPath === $realBase || !is_dir($fullPath)) {
            return false;
        }
        foreach (array_diff(scandir($fullPath) ?: [], ['.', '..']) as $item) {
            $child = $fullPath . DIRECTORY_SEPARATOR . $item;
            if (is_dir($child)) {
                $this->deleteDirectory(trim($path, '/') . '/' . $item);
            } else {
                @unlink($child);
            }
        }
        return @rmdir($fullPath);
    }

    public function rename(string $from, string $to): bool
    {
        $src = $this->resolveSafePath($from);
        $dst = $this->resolveSafePath($to);
        if (!file_exists($src)) {
            return false;
        }
        $dstDir = dirname($dst);
        if (!is_dir($dstDir)) {
            mkdir($dstDir, 0775, true);
        }
        return @rename($src, $dst);
    }

    public function copy(string $from, string $to): bool
    {
        $src = $this->resolveSafePath($from);
        $dst = $this->resolveSafePath($to);
        if (!is_file($src)) {
            return false;
        }
        $dstDir = dirname($dst);
        if (!is_dir($dstDir)) {
            mkdir($dstDir, 0775, true);
        }
        return @copy($src, $dst);
    }

    /**
     * List files inside a folder (non-recursive by default, or recursive when $recursive = true).
     */
    public function files(string $directory = '', bool $recursive = false): array
    {
        $dirPath = $directory === '' ? $this->resolveSafePath('') : $this->resolveSafePath($directory);
        if (!is_dir($dirPath)) {
            return [];
        }

        $base = rtrim(str_replace('\\', '/', realpath($this->getBasePath()) ?: $this->getBasePath()), '/');
        $results = [];

        if ($recursive) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dirPath, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && !str_starts_with($file->getFilename(), '.')) {
                    $norm = str_replace('\\', '/', $file->getPathname());
                    $results[] = ltrim(substr($norm, strlen($base)), '/');
                }
            }
        } else {
            foreach (array_diff(scandir($dirPath) ?: [], ['.', '..']) as $item) {
                if (str_starts_with($item, '.')) {
                    continue;
                }
                $full = $dirPath . DIRECTORY_SEPARATOR . $item;
                if (is_file($full)) {
                    $results[] = ($directory !== '' ? trim($directory, '/') . '/' : '') . $item;
                }
            }
        }

        sort($results);
        return $results;
    }

    /**
     * List immediate subdirectories inside a folder.
     */
    public function directories(string $directory = ''): array
    {
        $dirPath = $directory === '' ? $this->resolveSafePath('') : $this->resolveSafePath($directory);
        if (!is_dir($dirPath)) {
            return [];
        }

        $dirs = [];
        foreach (array_diff(scandir($dirPath) ?: [], ['.', '..']) as $item) {
            if (str_starts_with($item, '.')) {
                continue;
            }
            if (is_dir($dirPath . DIRECTORY_SEPARATOR . $item)) {
                $dirs[] = ($directory !== '' ? trim($directory, '/') . '/' : '') . $item;
            }
        }

        sort($dirs);
        return $dirs;
    }

    /**
     * Stream a file inline (for images/video/audio/PDF preview) with ETag & HTTP Range support.
     */
    public function stream(string $path, bool $asAttachment = false, ?string $downloadName = null): void
    {
        $fullPath = $this->resolveSafePath($path);
        if (!is_file($fullPath)) {
            http_response_code(404);
            echo 'File not found.';
            return;
        }

        $size = (int) filesize($fullPath);
        $mtime = (int) filemtime($fullPath);
        $etag = '"' . md5($fullPath . '|' . $size . '|' . $mtime) . '"';
        $mime = $this->mimeType($path);

        // Force attachment for active/scriptable content types (prevents stored XSS/HTML/SVG/PHP execution!)
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $forceDownload = $asAttachment
            || in_array($ext, array_merge(UploadedFile::BLOCKED_EXTENSIONS, ['html', 'htm', 'svg', 'xml', 'js', 'mjs']), true);

        $rawName = $downloadName ?? basename($fullPath);
        $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($rawName));

        if (!$forceDownload && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }

        header('Content-Type: ' . ($forceDownload ? 'application/octet-stream' : $mime));
        header('X-Content-Type-Options: nosniff');
        header('ETag: ' . $etag);
        header('Accept-Ranges: bytes');
        header('Cache-Control: public, max-age=86400');
        header('Content-Disposition: ' . ($forceDownload ? 'attachment' : 'inline') . '; filename="' . $safeFilename . '"');

        // Support HTTP Range requests for video/audio scrubbing
        $start = 0;
        $end = $size - 1;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string)$_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] !== '') {
                $start = max(0, (int)$m[1]);
            }
            if ($m[2] !== '') {
                $end = min($size - 1, (int)$m[2]);
            }
            if ($start <= $end && $start < $size) {
                http_response_code(206);
                header("Content-Range: bytes {$start}-{$end}/{$size}");
                header('Content-Length: ' . ($end - $start + 1));
                $fp = fopen($fullPath, 'rb');
                if ($fp) {
                    fseek($fp, $start);
                    $remaining = $end - $start + 1;
                    while ($remaining > 0 && !feof($fp)) {
                        $chunk = fread($fp, min(8192, $remaining));
                        if ($chunk === false) break;
                        echo $chunk;
                        $remaining -= strlen($chunk);
                    }
                    fclose($fp);
                }
                exit;
            }
        }

        header('Content-Length: ' . $size);
        readfile($fullPath);
        exit;
    }

    public function download(string $path, ?string $name = null): void
    {
        $this->stream($path, true, $name);
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        $instance = new static('public');
        return call_user_func_array([$instance, $method], $arguments);
    }
}
