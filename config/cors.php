<?php

$frontendUrl = rtrim((string) env('FRONTEND_URL', 'https://limitra.com.ng'), '/');
$extraOrigins = array_values(array_filter(array_map(
    static fn (string $origin): string => rtrim(trim($origin), '/'),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
)));

$defaultOrigins = array_values(array_unique(array_filter([
    $frontendUrl,
    'https://limitra.com.ng',
    'https://www.limitra.com.ng',
    ...$extraOrigins,
])));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => env('APP_ENV') === 'production'
        ? $defaultOrigins
        : array_values(array_unique([
            ...$defaultOrigins,
            'http://localhost:3000',
            'http://127.0.0.1:3000',
        ])),

    'allowed_origins_patterns' => [
        // Allow Limitra Chrome sourcing extension origin(s) when authenticated with Bearer token
        '#^chrome-extension://[a-z]{32}$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['X-Session-ID'],

    'max_age' => 86400,

    'supports_credentials' => false,
];
