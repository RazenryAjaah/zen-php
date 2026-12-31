<?php

namespace App\Core;

class UploadedFile
{
    /**
     * Safe default extension allowlist for public/general uploads (blocks executable scripts).
     */
    public const DEFAULT_ALLOWED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico',
        'pdf', 'txt', 'csv', 'json', 'md',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'zip', 'tar', 'gz', 'mp3', 'mp4', 'webm',
    ];

    public const BLOCKED_EXTENSIONS = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar',
        'pht', 'shtml', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash',
        'exe', 'bat', 'cmd', 'com', 'msi', 'dll', 'htaccess', 'htpasswd',
    ];

    protected string $name;
    protected string $type;
    protected string $tmpName;
    protected int $error;
    protected int $size;
    protected bool $testMode;

    public function __construct(array $fileData, bool $testMode = false)
    {
        $this->name = (string)($fileData['name'] ?? '');
        $this->type = (string)($fileData['type'] ?? '');
        $this->tmpName = (string)($fileData['tmp_name'] ?? '');
        $this->error = (int)($fileData['error'] ?? UPLOAD_ERR_NO_FILE);
        $this->size = (int)($fileData['size'] ?? 0);
        $this->testMode = $testMode;
    }

    public function getClientOriginalName(): string
    {
        return basename($this->name);
    }

    public function getClientOriginalExtension(): string
    {
        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }

    public function getMimeType(): string
    {
        if (is_file($this->tmpName) && function_exists('mime_content_type')) {
            return mime_content_type($this->tmpName) ?: $this->type;
        }
        return $this->type;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    public function getError(): int
    {
        return $this->error;
    }

    public function isValid(): bool
    {
        if ($this->error !== UPLOAD_ERR_OK || $this->tmpName === '') {
            return false;
        }

        if ($this->testMode) {
            return is_file($this->tmpName);
        }

        return is_uploaded_file($this->tmpName);
    }

    public function isSafeExtension(?array $allowedExtensions = null): bool
    {
        $ext = $this->getClientOriginalExtension();
        if ($ext === '' || in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            return false;
        }

        $allowed = $allowedExtensions ?? self::DEFAULT_ALLOWED_EXTENSIONS;
        return in_array($ext, array_map('strtolower', $allowed), true);
    }

    public function hashName(?string $path = null): string
    {
        $extension = $this->getClientOriginalExtension();
        $safeExt = ($extension !== '' && !in_array($extension, self::BLOCKED_EXTENSIONS, true))
            ? '.' . preg_replace('/[^a-z0-9]/', '', $extension)
            : '';

        $filename = bin2hex(random_bytes(16)) . $safeExt;
        return $path ? trim($path, '/') . '/' . $filename : $filename;
    }

    public function store(string $path = '', string $disk = 'public', ?array $allowedExtensions = null): ?string
    {
        if (!$this->isValid()) {
            return null;
        }

        if (!$this->isSafeExtension($allowedExtensions)) {
            throw new \InvalidArgumentException(
                "Upload rejected: extension '.{$this->getClientOriginalExtension()}' is not allowed."
            );
        }

        $targetPath = $this->hashName($path);
        $contents = file_get_contents($this->tmpName);
        if ($contents !== false && Storage::disk($disk)->put($targetPath, $contents)) {
            return $targetPath;
        }

        return null;
    }

    public function storeAs(string $path, string $name, string $disk = 'public', ?array $allowedExtensions = null): ?string
    {
        if (!$this->isValid()) {
            return null;
        }

        $targetExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($targetExt, self::BLOCKED_EXTENSIONS, true) || !$this->isSafeExtension($allowedExtensions)) {
            throw new \InvalidArgumentException("Upload rejected: unsafe file extension.");
        }

        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($name));
        $targetPath = ($path !== '' ? trim($path, '/') . '/' : '') . $safeName;
        $contents = file_get_contents($this->tmpName);
        if ($contents !== false && Storage::disk($disk)->put($targetPath, $contents)) {
            return $targetPath;
        }

        return null;
    }

    public function storePublicly(string $path = ''): ?string
    {
        return $this->store($path, 'public');
    }

    public function storePubliclyAs(string $path, string $name): ?string
    {
        return $this->storeAs($path, $name, 'public');
    }

    /**
     * Store ANY file type safely.
     * Script/executable extensions are automatically quarantined onto the non-public 'local' disk
     * so they can NEVER be executed directly by Apache/Nginx, while remaining safely downloadable.
     */
    public function storeAny(string $path = '', string $preferredDisk = 'public', bool $preserveName = true): ?array
    {
        if (!$this->isValid()) {
            return null;
        }

        $ext = $this->getClientOriginalExtension();
        $isDangerous = in_array($ext, self::BLOCKED_EXTENSIONS, true) || in_array($ext, ['html', 'htm', 'svg'], true);
        $disk = $isDangerous ? 'local' : $preferredDisk;

        if ($preserveName) {
            $base = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($this->getClientOriginalName(), PATHINFO_FILENAME));
            $base = trim((string)$base, '._-') ?: 'file';
            $safeExt = preg_replace('/[^a-z0-9]/', '', $ext);
            $filename = $base . ($safeExt !== '' ? '.' . $safeExt : '');
            $folder = trim($path, '/');
            $candidate = ($folder !== '' ? $folder . '/' : '') . $filename;

            // Avoid overwriting existing files with the same name
            $storage = Storage::disk($disk);
            if ($storage->exists($candidate)) {
                $candidate = ($folder !== '' ? $folder . '/' : '') . $base . '_' . substr(bin2hex(random_bytes(3)), 0, 6) . ($safeExt !== '' ? '.' . $safeExt : '');
            }
            $targetPath = $candidate;
        } else {
            $safeExt = preg_replace('/[^a-z0-9]/', '', $ext);
            $filename = bin2hex(random_bytes(12)) . ($safeExt !== '' ? '.' . $safeExt : '');
            $targetPath = ($path !== '' ? trim($path, '/') . '/' : '') . $filename;
        }

        $contents = file_get_contents($this->tmpName);
        if ($contents === false || !Storage::disk($disk)->put($targetPath, $contents)) {
            return null;
        }

        return [
            'path'          => $targetPath,
            'disk'          => $disk,
            'original_name' => $this->getClientOriginalName(),
            'extension'     => $ext,
            'mime'          => $this->getMimeType(),
            'size'          => strlen($contents),
            'quarantined'   => $isDangerous,
        ];
    }
}
