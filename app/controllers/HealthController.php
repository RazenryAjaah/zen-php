<?php

namespace App\Controllers;

use App\Core\App;
use App\Core\Cache;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use Database\Database;

/**
 * Standard Liveness (/health) & Readiness (/ready) Probes
 * Compatible with Docker HEALTHCHECK, Kubernetes, and API Gateways.
 */
class HealthController extends Controller
{
    /**
     * GET /health — Lightweight liveness check (no external I/O)
     */
    public function liveness(Request $request): string
    {
        return Response::make()->json([
            'status'        => 'ok',
            'service'       => getenv('APP_NAME') ?: 'Zen PHP Framework',
            'version'       => '11.0.0',
            'env'           => getenv('APP_ENV') ?: 'local',
            'frontend_mode' => App::frontendMode(),
            'timestamp'     => gmdate('Y-m-d\TH:i:s\Z'),
            'request_id'    => $request->requestId(),
        ], 200);
    }

    /**
     * GET /ready — Deep readiness check (Database, Cache, APP_KEY)
     */
    public function readiness(Request $request): string
    {
        $checks = [];
        $allHealthy = true;

        // 1. Database check
        try {
            $db = new Database();
            $dbOk = $db->ping();
            $checks['database'] = [
                'status' => $dbOk ? 'ok' : 'fail',
                'driver' => Database::driver(),
            ];
            if (!$dbOk) {
                $allHealthy = false;
            }
        } catch (\Throwable $e) {
            $allHealthy = false;
            $checks['database'] = [
                'status' => 'fail',
                'driver' => Database::driver(),
                'error'  => env('APP_DEBUG', false) ? $e->getMessage() : 'Database unreachable',
            ];
        }

        // 2. Cache check
        try {
            $probeKey = '_zen_health_' . bin2hex(random_bytes(4));
            Cache::put($probeKey, 'ok', 10);
            $cacheOk = Cache::get($probeKey) === 'ok';
            Cache::forget($probeKey);
            $checks['cache'] = [
                'status' => $cacheOk ? 'ok' : 'fail',
                'driver' => getenv('CACHE_DRIVER') ?: 'file',
            ];
            if (!$cacheOk) {
                $allHealthy = false;
            }
        } catch (\Throwable $e) {
            $allHealthy = false;
            $checks['cache'] = ['status' => 'fail'];
        }

        // 3. APP_KEY check
        $hasKey = trim((string)(getenv('APP_KEY') ?: '')) !== '';
        $checks['app_key'] = ['status' => $hasKey ? 'ok' : 'warning'];

        $httpCode = $allHealthy ? 200 : 503;

        return Response::make()->json([
            'status'     => $allHealthy ? 'ready' : 'degraded',
            'checks'     => $checks,
            'timestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
            'request_id' => $request->requestId(),
        ], $httpCode);
    }
}
