<?php

use App\Controllers\PulseController;
use App\Core\Request;
use App\Core\ViewCompiler;
use App\Core\ZenPulseComponent;
use Tests\Fixtures\ZenTestEmitter;
use Tests\Fixtures\ZenTestReceiver;

if (!class_exists('App\\Pulse\\ZenTestEmitter', false)) {
    class_alias(ZenTestEmitter::class, 'App\\Pulse\\ZenTestEmitter');
}
if (!class_exists('App\\Pulse\\ZenTestReceiver', false)) {
    class_alias(ZenTestReceiver::class, 'App\\Pulse\\ZenTestReceiver');
}

test('React-like <zen:Component /> tags compile static props, dynamic :props, and inner slot children', function () {
    $tpl = <<<'HTML'
<zen:ZenTestEmitter :count="$start" name="Sima" />
<zen:ZenTestReceiver title="Panel Sync">Slot untuk <strong>{{ $user }}</strong></zen:ZenTestReceiver>
HTML;

    $tmp = tempnam(sys_get_temp_dir(), 'zen_comp_') . '.zen.php';
    file_put_contents($tmp, $tpl);
    $compiled = ViewCompiler::compileFile($tmp);

    ob_start();
    (static function (string $__f, array $__d): void {
        extract($__d, EXTR_SKIP);
        require $__f;
    })($compiled, ['start' => 7, 'user' => 'Developer']);
    $html = (string) ob_get_clean();

    @unlink($tmp);
    @unlink($compiled);

    expect($html)->toContain('zen-component="ZenTestEmitter"');
    expect($html)->toContain('Sima');
    expect($html)->toContain('>7<');
    expect($html)->toContain('zen-component="ZenTestReceiver"');
    expect($html)->toContain('zen-listeners="[&quot;counter-updated&quot;]"');
    expect($html)->toContain('Panel Sync');
    expect($html)->toContain('Slot untuk <strong>Developer</strong>');
});

test('Zen Pulse components sign state with HMAC, dispatch data via #[On], trigger watchers, and block tampered/unauthorized actions', function () {
    $emitterHtml = ZenPulseComponent::renderComponent('ZenTestEmitter', ['count' => 10, 'name' => 'Sima']);
    preg_match('/zen-id="([^"]+)"/', $emitterHtml, $cId);
    preg_match('/zen-checksum="([^"]+)"/', $emitterHtml, $cCs);

    $receiverHtml = ZenPulseComponent::renderComponent('ZenTestReceiver', ['title' => 'Sync'], '<em>Slot Aktif</em>');
    preg_match('/zen-id="([^"]+)"/', $receiverHtml, $sId);
    preg_match('/zen-checksum="([^"]+)"/', $receiverHtml, $sCs);

    $ctrl = new PulseController();

    // 1. Valid signed increment(5) -> dispatches event
    $incReq = new Request([], [], [], ['REQUEST_METHOD' => 'POST'], [], json_encode([
        'id'        => $cId[1],
        'component' => 'ZenTestEmitter',
        'state'     => ['count' => 10, 'name' => 'Sima'],
        'checksum'  => $cCs[1],
        'action'    => 'increment',
        'args'      => [5],
    ]));
    $incRes = json_decode($ctrl->handle($incReq), true);
    expect($incRes['state']['count'])->toBe(15);
    expect($incRes['events'][0]['name'])->toBe('counter-updated');

    // 2. Tampered state rejected
    $tamperedReq = new Request([], [], [], ['REQUEST_METHOD' => 'POST'], [], json_encode([
        'id'        => $cId[1],
        'component' => 'ZenTestEmitter',
        'state'     => ['count' => 999999, 'name' => 'Hacker'],
        'checksum'  => $cCs[1],
        'action'    => 'increment',
    ]));
    expect(json_decode($ctrl->handle($tamperedReq), true)['error'])->toContain('checksum');

    // 3. Deliver event to receiver -> preserves slot & updates state
    $evtReq = new Request([], [], [], ['REQUEST_METHOD' => 'POST'], [], json_encode([
        'id'        => $sId[1],
        'component' => 'ZenTestReceiver',
        'state'     => ['lastCount' => 0, 'lastSender' => 'Zen Developer', 'slot' => '<em>Slot Aktif</em>', 'title' => 'Sync', 'updates' => 0],
        'checksum'  => $sCs[1],
        'event'     => $incRes['events'][0]['name'],
        'payload'   => $incRes['events'][0]['payload'],
    ]));
    $evtRes = json_decode($ctrl->handle($evtReq), true);
    expect($evtRes['state']['lastCount'])->toBe(15);
    expect($evtRes['state']['lastSender'])->toBe('Sima');
    expect($evtRes['state']['updates'])->toBe(1);
    expect($evtRes['html'])->toContain('<em>Slot Aktif</em>');

    // 4. Watcher updatedName() fires on property update
    $propReq = new Request([], [], [], ['REQUEST_METHOD' => 'POST'], [], json_encode([
        'id'        => $incRes['id'],
        'component' => 'ZenTestEmitter',
        'state'     => $incRes['state'],
        'checksum'  => $incRes['checksum'],
        'property'  => 'name',
        'value'     => 'Budi',
    ]));
    $propRes = json_decode($ctrl->handle($propReq), true);
    expect($propRes['state']['name'])->toBe('Budi');
    expect($propRes['events'][0]['payload'][0]['name'])->toBe('Budi');

    // 5. Undeclared event rejected
    $badEvtReq = new Request([], [], [], ['REQUEST_METHOD' => 'POST'], [], json_encode([
        'id'        => $evtRes['id'],
        'component' => 'ZenTestReceiver',
        'state'     => $evtRes['state'],
        'checksum'  => $evtRes['checksum'],
        'event'     => 'nonexistent-event',
        'payload'   => [],
    ]));
    expect(json_decode($ctrl->handle($badEvtReq), true)['error'])->toContain('no listener');
});
