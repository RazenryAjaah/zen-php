<?php

return [
    'version'            => env('API_VERSION', 'v1'),
    'default_per_page'   => (int) env('API_DEFAULT_PER_PAGE', 15),
    'max_per_page'       => (int) env('API_MAX_PER_PAGE', 100),
    'access_token_ttl'   => (int) env('JWT_ACCESS_TTL', 3600),       // 1 hour
    'refresh_token_ttl'  => (int) env('JWT_REFRESH_TTL', 2592000),   // 30 days
    'idempotency_ttl'    => (int) env('API_IDEMPOTENCY_TTL', 86400), // 24 hours
    'webhook_tolerance'  => (int) env('WEBHOOK_TOLERANCE', 300),     // 5 minutes
    'keys'               => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('API_KEYS', ''))
    ))),
];
