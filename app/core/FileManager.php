<?php

namespace App\Core;

/**
 * Zen PHP File Management Engine
 *
 * All-file-type safe uploads, automatic categorization, multi-criteria sorting & filtering,
 * folder management, inline preview HTML generation, and streaming download helpers.
 */
class FileManager
{
    public const CATEGORIES = [
        'image'    => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico', 'avif', 'tiff'],
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'md', 'csv', 'rtf', 'odt', 'ods'],
        'video'    => ['mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v', 'ogv'],
        'audio'    => ['mp3', 'wav', 'ogg', 'flac', 'aac', 'm4a', 'opus'],
        'archive'  => ['zip', 'rar', '7z', 'tar', 'gz', 'bz2', 'xz'],
        'code'     => ['json', 'xml', 'yaml', 'yml', 'sql', 'css', 'js', 'ts', 'jsx', 'tsx', 'html', 'htm', 'php', 'py', 'go', 'rs', 'java', 'env', 'ini', 'sh'],
    ];

    /**
     * Auto-categorize any file extension into image|document|video|audio|archive|code|other.
     */
    public static function categorize(string $extension): string
    {
        $ext = strtolower(ltrim($extension, '.'));
        foreach (self::CATEGORIES as $category => $exts) {
            if (in_array($ext, $exts, true)) {
                return $category;
            }
        }
        return 'other';
    }

    /**
     * Upload a single file safely (supports ALL file types when `allow_all => true`).
     * Potentially executable files are automatically quarantined onto the non-public `local` disk.
     */
    public static function upload(UploadedFile $file, string $folder = '', array $options = []): array
    {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Invalid or empty file upload.');
        }

        $maxSizeMb = (float)($options['max_size_mb'] ?? 50);
        $maxBytes = (int)($maxSizeMb * 1024 * 1024);
        if ($file->getSize() > $maxBytes) {
            throw new \InvalidArgumentException("File exceeds maximum allowed size of {$maxSizeMb} MB.");
        }

        $allowAll = (bool)($options['allow_all'] ?? true);
        $disk = (string)($options['disk'] ?? 'public');
        $preserveName = (bool)($options['preserve_name'] ?? true);

        if (!$allowAll && !$file->isSafeExtension($options['allowed_extensions'] ?? null)) {
            throw new \InvalidArgumentException("Extension '.{$file->getClientOriginalExtension()}' is not allowed.");
        }

        $stored = $file->storeAny($folder, $disk, $preserveName);
        if ($stored === null) {
            throw new \RuntimeException('Failed to store uploaded file.');
        }

        return self::buildMeta($stored['path'], $stored['disk'], $stored['quarantined']);
    }

    /**
     * Upload multiple files at once; returns array of uploaded file metadata & any per-file errors.
     *
     * @param UploadedFile[] $files
     */
    public static function uploadMany(array $files, string $folder = '', array $options = []): array
    {
        $uploaded = [];
        $errors = [];

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            try {
                $uploaded[] = self::upload($file, $folder, $options);
            } catch (\Throwable $e) {
                $errors[] = [
                    'file'  => $file->getClientOriginalName(),
                    'error' => $e->getMessage(),
                ];
            }
        }

        return ['uploaded' => $uploaded, 'errors' => $errors];
    }

    /**
     * List, filter, search, and sort files across disks & folders.
     *
     * Supported $options:
     *  - folder    : string (relative subfolder, default '')
     *  - disk      : 'all' | 'public' | 'local' (default 'all')
     *  - category  : 'all' | 'image' | 'document' | 'video' | 'audio' | 'archive' | 'code' | 'other'
     *  - extension : string (optional exact extension filter, e.g. 'pdf')
     *  - search    : string (case-insensitive filename search)
     *  - sort      : 'date' | 'name' | 'size' | 'type' (default 'date')
     *  - order     : 'asc' | 'desc' (default 'desc')
     *  - recursive : bool (default false; auto-true when search or category filter is active!)
     */
    public static function list(array $options = []): array
    {
        $folder = trim(str_replace('\\', '/', (string)($options['folder'] ?? '')), '/');
        $diskOpt = strtolower((string)($options['disk'] ?? 'all'));
        $category = strtolower((string)($options['category'] ?? 'all'));
        $extension = strtolower(ltrim((string)($options['extension'] ?? ''), '.'));
        $search = trim((string)($options['search'] ?? ''));
        $sort = strtolower((string)($options['sort'] ?? 'date'));
        $order = strtolower((string)($options['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $recursive = isset($options['recursive'])
            ? (bool)$options['recursive']
            : ($search !== '' || ($category !== '' && $category !== 'all') || $extension !== '');

        $disks = $diskOpt === 'all' ? ['public', 'local'] : [$diskOpt];

        $allItems = [];
        $folderSet = [];
        $byCategory = [
            'image' => 0, 'document' => 0, 'video' => 0,
            'audio' => 0, 'archive' => 0, 'code' => 0, 'other' => 0,
        ];
        $totalSize = 0;

        foreach ($disks as $diskName) {
            $storage = Storage::disk($diskName);
            foreach ($storage->directories($folder) as $dir) {
                $folderSet[$dir] = [
                    'name' => basename($dir),
                    'path' => $dir,
                ];
            }

            foreach ($storage->files($folder, $recursive) as $relPath) {
                $meta = self::buildMeta($relPath, $diskName, $diskName === 'local');
                $byCategory[$meta['category']] = ($byCategory[$meta['category']] ?? 0) + 1;
                $totalSize += $meta['size'];

                if ($category !== '' && $category !== 'all' && $meta['category'] !== $category) {
                    continue;
                }
                if ($extension !== '' && $meta['extension'] !== $extension) {
                    continue;
                }
                if ($search !== '' && !str_contains(strtolower($meta['name']), strtolower($search)) && !str_contains(strtolower($meta['path']), strtolower($search))) {
                    continue;
                }

                $allItems[] = $meta;
            }
        }

        // Sort items
        usort($allItems, function (array $a, array $b) use ($sort, $order): int {
            $cmp = match ($sort) {
                'name' => strnatcasecmp($a['name'], $b['name']),
                'size' => $a['size'] <=> $b['size'],
                'type' => strcmp($a['category'] . '.' . $a['extension'], $b['category'] . '.' . $b['extension']),
                default => $a['modified_at'] <=> $b['modified_at'],
            };
            if ($cmp === 0) {
                $cmp = strnatcasecmp($a['name'], $b['name']);
            }
            return $order === 'asc' ? $cmp : -$cmp;
        });

        ksort($folderSet);

        return [
            'folder'  => $folder,
            'folders' => array_values($folderSet),
            'items'   => $allItems,
            'stats'   => [
                'total_files'      => array_sum($byCategory),
                'filtered_files'   => count($allItems),
                'total_size'       => $totalSize,
                'total_size_human' => self::formatBytes($totalSize),
                'by_category'      => $byCategory,
            ],
        ];
    }

    public static function buildMeta(string $path, string $disk = 'public', bool $quarantined = false): array
    {
        $storage = Storage::disk($disk);
        $size = $storage->size($path);
        $mtime = $storage->lastModified($path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $category = self::categorize($ext);

        return [
            'name'          => basename($path),
            'path'          => $path,
            'folder'        => dirname($path) === '.' ? '' : str_replace('\\', '/', dirname($path)),
            'disk'          => $disk,
            'extension'     => $ext,
            'category'      => $category,
            'mime'          => $storage->mimeType($path),
            'size'          => $size,
            'size_human'    => self::formatBytes($size),
            'modified_at'   => $mtime,
            'modified_iso'  => $mtime > 0 ? gmdate('Y-m-d\TH:i:s\Z', $mtime) : null,
            'url'           => self::url($path, $disk),
            'preview_url'   => self::previewUrl($path, $disk),
            'download_url'  => self::downloadUrl($path, $disk),
            'quarantined'   => $quarantined,
        ];
    }

    public static function url(string $path, string $disk = 'public'): string
    {
        if ($disk === 'public') {
            return Storage::disk('public')->url($path);
        }
        return self::previewUrl($path, $disk);
    }

    public static function previewUrl(string $path, string $disk = 'public'): string
    {
        return baseUrl('api/v1/files/view?disk=' . rawurlencode($disk) . '&path=' . rawurlencode(ltrim($path, '/')));
    }

    public static function downloadUrl(string $path, string $disk = 'public'): string
    {
        return baseUrl('api/v1/files/download?disk=' . rawurlencode($disk) . '&path=' . rawurlencode(ltrim($path, '/')));
    }

    /**
     * Render smart, ready-to-use HTML preview for any file type (image, video, audio, PDF/file card).
     */
    public static function previewHtml(string $path, array $attrs = [], string $disk = 'public'): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $cat = self::categorize($ext);
        $name = basename($path);
        $class = e((string)($attrs['class'] ?? 'max-w-full rounded-xl'));
        $alt = e((string)($attrs['alt'] ?? $name));
        $src = e(self::previewUrl($path, $disk));
        $dl = e(self::downloadUrl($path, $disk));

        if ($cat === 'image' && $ext !== 'svg') {
            return "<img src=\"{$src}\" alt=\"{$alt}\" class=\"{$class}\" loading=\"lazy\">";
        }
        if ($cat === 'video') {
            return "<video controls class=\"{$class}\" preload=\"metadata\"><source src=\"{$src}\"></video>";
        }
        if ($cat === 'audio') {
            return "<audio controls class=\"{$class}\" preload=\"metadata\"><source src=\"{$src}\"></audio>";
        }

        $badge = strtoupper($ext ?: 'FILE');
        return "<a href=\"{$dl}\" class=\"inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-slate-800 hover:bg-slate-700 text-slate-100 text-sm border border-slate-700 transition\">"
            . "<span class=\"px-1.5 py-0.5 rounded bg-sky-500/20 text-sky-300 font-mono text-xs font-bold\">{$badge}</span>"
            . "<span>" . e($name) . "</span></a>";
    }

    public static function createFolder(string $folderPath, string $disk = 'public'): bool
    {
        $clean = trim(str_replace('\\', '/', $folderPath), '/');
        if ($clean === '') {
            throw new \InvalidArgumentException('Folder name cannot be empty.');
        }
        return Storage::disk($disk)->makeDirectory($clean);
    }

    public static function rename(string $from, string $to, string $disk = 'public'): bool
    {
        $toExt = strtolower(pathinfo($to, PATHINFO_EXTENSION));
        if ($disk === 'public' && in_array($toExt, array_merge(UploadedFile::BLOCKED_EXTENSIONS, ['html', 'htm', 'svg']), true)) {
            throw new \InvalidArgumentException("Cannot rename file on public disk to unsafe extension '.{$toExt}'.");
        }
        return Storage::disk($disk)->rename($from, $to);
    }

    public static function delete(string $path, string $disk = 'public'): bool
    {
        $storage = Storage::disk($disk);
        if ($storage->delete($path)) {
            return true;
        }
        return $storage->deleteDirectory($path);
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $val = $bytes / 1024;
        foreach ($units as $unit) {
            if ($val < 1024 || $unit === 'TB') {
                return round($val, 2) . ' ' . $unit;
            }
            $val /= 1024;
        }
        return round($val, 2) . ' TB';
    }
}
