<?php

return [
    'low_stock_threshold' => (int) env('DIGITAL_KEY_LOW_STOCK_THRESHOLD', 15),
    'expiry_warning_days' => (int) env('DIGITAL_EXPIRY_WARNING_DAYS', 3),
    'free_trial_enabled' => (bool) env('DIGITAL_FREE_TRIAL_ENABLED', false),
    'public_subscription_base_url' => env('DIGITAL_SUBSCRIPTION_BASE_URL', env('APP_URL')),
    'allowed_subscription_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('DIGITAL_SUBSCRIPTION_ALLOWED_HOSTS', ''))
    ))),
    'upstream_timeout_seconds' => (int) env('DIGITAL_SUBSCRIPTION_TIMEOUT', 10),
    'max_response_bytes' => (int) env('DIGITAL_SUBSCRIPTION_MAX_BYTES', 2097152),
];
