<?php

return [
    'enabled' => env('IHUB_DEPLOYMENT', false),
    'application' => env('IHUB_APPLICATION', 'hub'),
    'hub' => env('IHUB_HUB', 'hub'),
    'operations' => json_decode(env('IHUB_OPERATIONS', '{}'), true, flags: JSON_THROW_ON_ERROR),
    'catalog_path' => env('IHUB_CATALOG_PATH'),
    'step_timeout' => (int) env('IHUB_STEP_TIMEOUT', 120),
];
