<?php

// Explicit CORS (S-30): same-site SPA by default; only the configured
// frontend origin (plus local dev) may read API responses cross-origin.
// Never '*' with credentials.
$frontend = rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/');

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    // Localhost origins are dev-only; never credentialed in production.
    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        [$frontend],
        env('APP_ENV') === 'production' ? [] : ['http://localhost:5173', 'http://127.0.0.1:5173'],
    )))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Accept', 'X-CSRF-TOKEN', 'X-XSRF-TOKEN', 'X-Request-Id'],
    'exposed_headers' => ['X-Request-Id'],
    'max_age' => 600,
    'supports_credentials' => true,
];
