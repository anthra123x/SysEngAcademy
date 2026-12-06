<?php

return [
    'provider' => env('SANDBOX_ENGINE_PROVIDER', 'piston'),

    'url' => rtrim((string) env('SANDBOX_ENGINE_URL', ''), '/'),

    'api_key' => (string) env('SANDBOX_API_KEY', ''),

    'timeout_seconds' => (int) env('SANDBOX_TIMEOUT_SECONDS', 12),

    'max_test_cases' => (int) env('SANDBOX_MAX_TEST_CASES', 20),

    'max_request_budget_ms' => (int) env('SANDBOX_REQUEST_BUDGET_MS', 25000),

    'daily_quota' => (int) env('SANDBOX_DAILY_QUOTA', 300),

    'rate_limit_per_minute' => (int) env('SANDBOX_RATE_LIMIT_MAX', 20),

    'run_timeout_ms' => (int) env('SANDBOX_RUN_TIMEOUT_MS', 3000),

    'compile_timeout_ms' => (int) env('SANDBOX_COMPILE_TIMEOUT_MS', 10000),

    'run_memory_limit_bytes' => (int) env('SANDBOX_MEMORY_LIMIT_BYTES', 134217728),
];
