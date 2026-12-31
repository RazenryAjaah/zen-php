<?php

use App\Controllers\HealthController;
use App\Core\OpenApiGenerator;
use App\Core\Request;
use App\Core\Route;

test('application health, readiness, and live OpenAPI spec endpoints respond cleanly', function () {
    $this->refreshDatabase();

    $healthCtrl = new HealthController();
    $req = new Request([], [], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/health']);

    $health = json_decode($healthCtrl->liveness($req), true);
    expect($health['status'])->toBe('ok');
    expect($health['version'])->toBe('11.0.0');
    expect($health['request_id'])->not->toBeNull();

    $ready = json_decode($healthCtrl->readiness($req), true);
    expect($ready['status'])->toBe('ready');
    expect($ready['checks']['database']['status'])->toBe('ok');
    expect($ready['checks']['cache']['status'])->toBe('ok');

    require dirname(__DIR__, 2) . '/routes/api.php';
    $spec = OpenApiGenerator::generate();
    expect($spec['openapi'])->toBe('3.0.3');
    expect($spec['paths'])->toHaveKey('/api/v1/ping');
    expect($spec['paths'])->toHaveKey('/api/v1/auth/login');
});
