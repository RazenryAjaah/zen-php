<?php

use App\Core\Compiler;
use App\Core\UiSwitcher;

test('Compiler detects unused imports and unused local variables accurately', function () {
    $sampleCode = <<<'PHP'
<?php

namespace App\Demo;

use App\Core\UsedClass;
use App\Core\TotallyUnusedImport;
use App\Core\AnotherClass as UnusedAlias;

class DemoService
{
    public function run(int $input): int
    {
        $used = new UsedClass();
        $deadVar = 'never read anywhere';
        $sum = $input + 10;
        return $sum + (int)($used !== null);
    }
}
PHP;

    $unusedImports = Compiler::findUnusedImports($sampleCode);
    $importNames = array_column($unusedImports, 'alias');
    expect($importNames)->toContain('TotallyUnusedImport');
    expect($importNames)->toContain('UnusedAlias');
    expect($importNames)->not()->toContain('UsedClass');

    $unusedVars = Compiler::findUnusedVariables($sampleCode);
    $varNames = array_column($unusedVars, 'variable');
    expect($varNames)->toContain('$deadVar');
    expect($varNames)->not()->toContain('$used');
    expect($varNames)->not()->toContain('$sum');
    expect($varNames)->not()->toContain('$input');
});

test('Compiler minifies PHP views safely without corrupting PHP tags or scripts', function () {
    $html = "<div>\n   <!-- remove this comment -->\n   <h1><?= e(\$title) ?></h1>\n   <script>\n     const x = 1;  // keep script intact\n   </script>\n</div>";
    $min = Compiler::minifyPhpView($html);

    expect($min)->not()->toContain('remove this comment');
    expect($min)->toContain('<h1><?= e($title) ?></h1>');
    expect($min)->toContain('const x = 1;  // keep script intact');
    expect(strlen($min))->toBeLessThan(strlen($html));
});

test('UiSwitcher cleanly removes previous UI files and dynamically scaffolds target UI', function () {
    $tmpDir = sys_get_temp_dir() . '/zen_ui_test_' . bin2hex(random_bytes(4));
    mkdir($tmpDir . '/routes', 0775, true);
    file_put_contents($tmpDir . '/.env', "ZEN_FRONTEND=inertia\n");

    // 1. Switch to Inertia -> React files exist, Pulse files absent
    $r1 = UiSwitcher::switch('inertia', $tmpDir);
    expect($r1['mode'])->toBe('inertia');
    expect(file_exists($tmpDir . '/resources/js/app.jsx'))->toBeTrue();
    expect(file_exists($tmpDir . '/resources/js/Pages/Dashboard.jsx'))->toBeTrue();
    expect(file_exists($tmpDir . '/app/pulse/Counter.php'))->toBeFalse();

    // 2. Switch to Pulse -> React resources/js REMOVED, Pulse scaffolded
    $r2 = UiSwitcher::switch('pulse', $tmpDir);
    expect($r2['mode'])->toBe('pulse');
    expect($r2['removed'])->toContain('resources/js');
    expect(is_dir($tmpDir . '/resources/js'))->toBeFalse();
    expect(file_exists($tmpDir . '/app/pulse/Counter.php'))->toBeTrue();
    expect(file_exists($tmpDir . '/public/js/zen-pulse.js'))->toBeTrue();

    // 3. Switch to API -> ALL frontend files REMOVED
    $r3 = UiSwitcher::switch('api', $tmpDir);
    expect($r3['mode'])->toBe('api');
    expect(is_dir($tmpDir . '/app/pulse'))->toBeFalse();
    expect(is_dir($tmpDir . '/public/js'))->toBeFalse();
    expect(file_exists($tmpDir . '/vite.config.js'))->toBeFalse();

    // 4. Switch back to Hybrid -> BOTH Inertia and Pulse restored cleanly!
    $r4 = UiSwitcher::switch('hybrid', $tmpDir);
    expect($r4['mode'])->toBe('hybrid');
    expect(file_exists($tmpDir . '/resources/js/app.jsx'))->toBeTrue();
    expect(file_exists($tmpDir . '/app/pulse/Counter.php'))->toBeTrue();

    // Cleanup temp dir
    $clean = function ($p) use (&$clean) {
        if (!file_exists($p)) return;
        if (is_file($p)) { @unlink($p); return; }
        foreach (array_diff(scandir($p), ['.', '..']) as $item) { $clean($p . '/' . $item); }
        @rmdir($p);
    };
    $clean($tmpDir);
});
