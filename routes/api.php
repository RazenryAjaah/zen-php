<?php

use App\Controllers\Api\AuthApiController;
use App\Core\Response;
use App\Core\Route;
use App\Middleware\ApiAccessLogMiddleware;

Route::apiVersion('v1', function () {
    // Health / Connectivity Ping
    Route::get('/ping', function () {
        return Response::apiSuccess([
            'service' => getenv('APP_NAME') ?: 'Zen PHP Framework',
            'version' => '11.0.0',
            'status'  => 'online',
        ], 'Pong');
    })->name('api.ping');

    // Stateless JWT Authentication API (Access + Refresh Token Rotation + Revocation)
    Route::post('/auth/register', [AuthApiController::class, 'register'])->middleware('throttle:10,1')->name('api.auth.register');
    Route::post('/auth/login', [AuthApiController::class, 'login'])->middleware('throttle:10,1')->name('api.auth.login');
    Route::post('/auth/refresh', [AuthApiController::class, 'refresh'])->middleware('throttle:20,1')->name('api.auth.refresh');
    Route::post('/auth/logout', [AuthApiController::class, 'logout'])->middleware('auth')->name('api.auth.logout');
    Route::get('/auth/me', [AuthApiController::class, 'me'])->middleware('auth')->name('api.auth.me');

    // Register your application API endpoints below:
    // Example:
    // Route::get('/orders', [OrderApiController::class, 'index'])->middleware(['auth', 'etag'])->name('api.orders.index');
    // Route::post('/orders', [OrderApiController::class, 'store'])->middleware(['auth', 'idempotent'])->name('api.orders.store');
}, [ApiAccessLogMiddleware::class]);
