<?php

use App\Core\App;
use App\Core\Container;
use App\Core\PluginManager;
use App\Core\Request;
use App\Core\Route;

// --- Fixture classes for recursive auto-wiring tests ---
interface ZenTestPaymentGateway {
    public function provider(): string;
}

class ZenTestMidtransGateway implements ZenTestPaymentGateway {
    public function provider(): string { return 'midtrans'; }
}

class ZenTestRepo {
    public function tag(): string { return 'repo-ok'; }
}

class ZenTestService {
    public function __construct(
        public ZenTestRepo $repo,
        public ZenTestPaymentGateway $gateway
    ) {}
}

class ZenTestController {
    public function __construct(public ZenTestService $service) {}

    public function show(Request $request, ZenTestRepo $repo, int $id): string {
        return jsonResponse([
            'id'       => $id,
            'repo'     => $repo->tag(),
            'gateway'  => $this->service->gateway->provider(),
            'method'   => $request->method(),
        ]);
    }
}

class ZenCircularA {
    public function __construct(public ZenCircularB $b) {}
}

class ZenCircularB {
    public function __construct(public ZenCircularA $a) {}
}

test('IoC Container performs recursive constructor auto-wiring, interface binding, and singletons', function () {
    app()->bind(ZenTestPaymentGateway::class, ZenTestMidtransGateway::class);
    app()->singleton(ZenTestRepo::class);

    $service1 = app(ZenTestService::class);
    $service2 = app(ZenTestService::class);

    expect($service1)->toBeInstanceOf(ZenTestService::class);
    expect($service1->repo)->toBeInstanceOf(ZenTestRepo::class);
    expect($service1->gateway->provider())->toBe('midtrans');

    // Singleton repo is shared across distinct Service resolutions
    expect($service1->repo)->toBe($service2->repo);
    expect($service1)->not()->toBe($service2);
});

test('IoC Container detects circular dependencies cleanly', function () {
    expect(fn() => app(ZenCircularA::class))
        ->toThrow(\RuntimeException::class, 'Circular dependency detected');
});

test('Route::resolve() auto-wires controllers, method dependencies, typed route params, and closures', function () {
    app()->bind(ZenTestPaymentGateway::class, ZenTestMidtransGateway::class);

    Route::get('/orders/{id}', [ZenTestController::class, 'show'])->name('test.orders.show');
    Route::get('/closure/{id}', function (ZenTestService $svc, int $id) {
        return jsonResponse(['id' => $id, 'gw' => $svc->gateway->provider()]);
    });

    $res1 = json_decode(Route::resolve(new Request([], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/orders/42'])), true);
    expect($res1)->toBe([
        'id'      => 42,
        'repo'    => 'repo-ok',
        'gateway' => 'midtrans',
        'method'  => 'GET',
    ]);

    $res2 = json_decode(Route::resolve(new Request([], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/closure/99'])), true);
    expect($res2)->toBe(['id' => 99, 'gw' => 'midtrans']);
});

test('PluginManager scaffolds, autoloads, boots, routes, renders namespaced views, runs CLI commands, and toggles plugins', function () {
    $tmpPlugins = sys_get_temp_dir() . '/zen_plugins_' . bin2hex(random_bytes(4));
    mkdir($tmpPlugins, 0775, true);

    $uniqueName = 'DemoExt' . strtoupper(bin2hex(random_bytes(2)));
    $slug = \App\Core\Str::slug($uniqueName);

    try {
        PluginManager::setPluginsPath($tmpPlugins);

        // 1. Scaffold plugin
        $info = PluginManager::scaffold($uniqueName, $tmpPlugins);
        expect($info['name'])->toBe($uniqueName);
        expect(is_file("{$tmpPlugins}/{$uniqueName}/plugin.json"))->toBeTrue();
        expect(is_file("{$tmpPlugins}/{$uniqueName}/{$uniqueName}Plugin.php"))->toBeTrue();

        // 2. Discover & Boot plugin (dynamic PSR-4 autoload + IoC register + boot)
        PluginManager::boot();
        expect(PluginManager::loaded())->toHaveKey($uniqueName);

        // 3. Load & dispatch plugin route (verifies auto-wired PluginController!)
        PluginManager::loadRoutes();
        $apiRes = Route::resolve(new Request([], [], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI'    => "/api/v1/plugins/{$slug}",
        ]));
        expect($apiRes['success'])->toBeTrue();
        expect($apiRes['data']['plugin'])->toBe($uniqueName);

        // 4. Render namespaced plugin Blade view (`slug::index`)
        ob_start();
        App::View("{$slug}::index", ['title' => 'Halo Plugin']);
        $viewHtml = (string) ob_get_clean();
        expect($viewHtml)->toContain('Halo Plugin');

        // 5. Execute plugin custom CLI command (`slug:info`)
        $cmds = PluginManager::commands();
        expect($cmds)->toHaveKey("{$slug}:info");
        ob_start();
        ($cmds["{$slug}:info"]['handler'])([]);
        $cmdOut = (string) ob_get_clean();
        expect(json_decode($cmdOut, true)['plugin'])->toBe($uniqueName);

        // 6. Disable & re-enable plugin cleanly
        expect(PluginManager::setEnabled($uniqueName, false))->toBeTrue();
        PluginManager::boot();
        expect(PluginManager::loaded())->not()->toHaveKey($uniqueName);

        expect(PluginManager::setEnabled($uniqueName, true))->toBeTrue();
        PluginManager::boot();
        expect(PluginManager::loaded())->toHaveKey($uniqueName);
    } finally {
        PluginManager::reset();
        $clean = function ($p) use (&$clean) {
            if (!file_exists($p)) return;
            if (is_file($p)) { @unlink($p); return; }
            foreach (array_diff(scandir($p), ['.', '..']) as $item) { $clean($p . '/' . $item); }
            @rmdir($p);
        };
        $clean($tmpPlugins);
    }
});
