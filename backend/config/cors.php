<?php

$defaultOrigins = [
    'https://www.sysengacademy.site',
    'https://sysengacademy.site',
];

if (env('APP_ENV', 'production') !== 'production') {
    $defaultOrigins[] = 'http://localhost:4200';
    $defaultOrigins[] = 'http://127.0.0.1:4200';
}

$configured = trim((string) env('CORS_ALLOWED_ORIGINS', ''));
$allowedOrigins = $configured !== ''
    ? array_values(array_filter(array_map('trim', explode(',', $configured)), fn ($o) => $o !== '' && $o !== '*'))
    : $defaultOrigins;

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'X-Requested-With'],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => true,

];
