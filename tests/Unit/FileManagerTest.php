<?php

use App\Core\FileManager;
use App\Core\UploadedFile;
use App\Models\User;
use Database\MigrationRunner;

test('FileManager categorizes, uploads all file types safely, sorts, filters, searches, renames, and deletes', function () {
    $folder = '_pest_fm_' . bin2hex(random_bytes(3));
    $tmpFiles = [];

    $makeUpload = function (string $name, string $content) use (&$tmpFiles): UploadedFile {
        $tmp = tempnam(sys_get_temp_dir(), 'zen_fm_');
        file_put_contents($tmp, $content);
        $tmpFiles[] = $tmp;
        return new UploadedFile([
            'name'     => $name,
            'type'     => 'application/octet-stream',
            'tmp_name' => $tmp,
            'error'    => UPLOAD_ERR_OK,
            'size'     => strlen($content),
        ], true);
    };

    try {
        // 1. Upload multiple file types (image, document, archive, custom binary, and dangerous script)
        $img = FileManager::upload($makeUpload('banner.png', str_repeat('A', 200)), $folder);
        $doc = FileManager::upload($makeUpload('alpha_report.pdf', str_repeat('B', 500)), $folder);
        $zip = FileManager::upload($makeUpload('backup.zip', str_repeat('C', 50)), $folder);
        $php = FileManager::upload($makeUpload('script.php', '<?php echo 1;'), $folder);

        expect($img['category'])->toBe('image');
        expect($img['disk'])->toBe('public');
        expect($doc['category'])->toBe('document');
        expect($zip['category'])->toBe('archive');

        // Executable script MUST be automatically quarantined onto private 'local' disk!
        expect($php['disk'])->toBe('local');
        expect($php['quarantined'])->toBeTrue();

        // 2. Sort by name ASC
        $byName = FileManager::list(['folder' => $folder, 'sort' => 'name', 'order' => 'asc']);
        $names = array_column($byName['items'], 'name');
        expect($names)->toBe(['alpha_report.pdf', 'backup.zip', 'banner.png', 'script.php']);

        // 3. Sort by size DESC
        $bySize = FileManager::list(['folder' => $folder, 'sort' => 'size', 'order' => 'desc']);
        expect($bySize['items'][0]['name'])->toBe('alpha_report.pdf');

        // 4. Filter by category & search
        $onlyDocs = FileManager::list(['folder' => $folder, 'category' => 'document']);
        expect($onlyDocs['items'])->toHaveCount(1);
        expect($onlyDocs['items'][0]['name'])->toBe('alpha_report.pdf');

        $searchRes = FileManager::list(['folder' => $folder, 'search' => 'banner']);
        expect($searchRes['items'])->toHaveCount(1);

        // 5. Folder creation & rename
        expect(FileManager::createFolder($folder . '/sub'))->toBeTrue();
        expect(FileManager::rename($doc['path'], $folder . '/renamed_report.pdf', 'public'))->toBeTrue();
        expect(storage('public')->exists($folder . '/renamed_report.pdf'))->toBeTrue();

        // Renaming public file to .php MUST be blocked
        expect(fn() => FileManager::rename($img['path'], $folder . '/evil.php', 'public'))
            ->toThrow(\InvalidArgumentException::class);

        // 6. Global helpers (file_preview, file_url, file_download_url, flash)
        expect(file_preview($img['path']))->toContain('<img ');
        expect(file_preview($folder . '/demo.mp4'))->toContain('<video ');
        expect(file_preview($folder . '/song.mp3'))->toContain('<audio ');
        expect(file_preview($folder . '/renamed_report.pdf'))->toContain('PDF');
        expect(file_url($img['path']))->toContain('uploads/');
        expect(file_download_url($img['path']))->toContain('api/v1/files/download');

        flash('notice', 'File uploaded!');
        expect(flash('notice'))->toBe('File uploaded!');
        expect(flash('notice'))->toBeNull();
    } finally {
        FileManager::delete($folder, 'public');
        FileManager::delete($folder, 'local');
        foreach ($tmpFiles as $t) {
            @unlink($t);
        }
    }
});

test('Model::search performs multi-column LIKE queries safely', function () {
    (new MigrationRunner())->run();
    User::create(['name' => 'Zen Developer', 'email' => 'dev@zen.io', 'password' => 'x']);
    User::create(['name' => 'Alice Admin', 'email' => 'alice@zen.io', 'password' => 'y']);
    User::create(['name' => 'Budget Guest', 'email' => 'guest@other.io', 'password' => 'z']);

    $found = User::search(['name', 'email'], 'zen.io')->get();
    expect($found->count())->toBe(2);
});
