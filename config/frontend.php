<?php

/**
 * Zen PHP Dynamic Frontend Configuration
 *
 * Supported modes (non-destructive, switchable anytime via `php zen ui:switch <mode>`):
 * - 'pulse'   : Server-driven reactive PHP/Blade components via Zen Pulse
 * - 'inertia' : Fullstack React 18 SPA via Inertia.js + Vite HMR
 * - 'hybrid'  : Both Zen Pulse & Inertia React active simultaneously
 * - 'api'     : Dedicated REST API mode with auto-generated Swagger UI at /docs
 */
return [
    'mode' => strtolower((string)(getenv('ZEN_FRONTEND') ?: 'inertia')),

    'default_layout' => [
        'pulse'   => 'main',
        'inertia' => 'app',
    ],

    'vite' => [
        'dev_url'     => getenv('VITE_DEV_URL') ?: 'http://localhost:5173',
        'manifest'    => 'public/build/manifest.json',
        'entrypoints' => [
            'css' => 'resources/css/app.css',
            'js'  => 'resources/js/app.jsx',
        ],
    ],

    'pulse' => [
        'endpoint'     => '/_zen/pulse',
        'sse_endpoint' => '/_zen/sse',
        'sign_state'   => true,
        'csrf'         => true,
    ],
];
