<?php

use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\PulseController;
use App\Controllers\RealtimeController;
use App\Core\OpenApiGenerator;
use App\Core\Response;
use App\Core\Route;

// Application Entry
Route::get('/', [HomeController::class, 'index'])->name('home');

// Zen Pulse Reactive Engine & SSE Endpoints
Route::post('/_zen/pulse', [PulseController::class, 'handle'])->name('zen.pulse');
Route::get('/_zen/sse', [RealtimeController::class, 'stream'])->name('zen.sse');

// Auto-Generated API Documentation (Swagger UI, Scalar UI, OpenAPI 3.0 & Postman v2.1)
Route::get('/docs', fn() => view('docs.swagger'))->name('docs');
Route::get('/docs/scalar', fn() => view('docs.scalar'))->name('docs.scalar');
Route::get('/docs/openapi.json', fn() => Response::make()->json(OpenApiGenerator::generate(), 200))->name('docs.openapi');
Route::get('/docs/postman.json', fn() => Response::make()->json(OpenApiGenerator::exportPostman(), 200))->name('docs.postman');

// Liveness & Readiness Probes (Docker / Kubernetes)
Route::get('/health', [HealthController::class, 'liveness'])->name('health');
Route::get('/ready', [HealthController::class, 'readiness'])->name('ready');
