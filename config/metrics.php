<?php

$operations = [];
foreach (json_decode(file_get_contents(base_path('scripts/deployment_catalog.json')), true, flags: JSON_THROW_ON_ERROR) as $module => $definition) {
    foreach ($definition['operations'] as $operation) {
        $operations[$operation] = $module;
    }
}

return [
    'enabled' => env('METRICS_ENABLED', true),
    'admins' => array_filter(array_map('trim', explode(',', (string) env('METRICS_ADMIN_UUIDS', env('BILLING_ADMIN_UUIDS', ''))))),
    'modules' => $operations,
    'detail_days' => (int) env('METRICS_DETAIL_DAYS', 30),
    'hourly_days' => (int) env('METRICS_HOURLY_DAYS', 90),
    'daily_days' => (int) env('METRICS_DAILY_DAYS', 730),
    'stuck_seconds' => max(1, (int) env('METRICS_STUCK_SECONDS', 600)),
    'error_percent' => (float) env('METRICS_ERROR_PERCENT', 5),
    'min_samples' => max(1, (int) env('METRICS_MIN_SAMPLES', 20)),
    'limit_percent' => (float) env('METRICS_LIMIT_PERCENT', 90),
    'cooldown' => max(60, (int) env('METRICS_ALERT_COOLDOWN', 3600)),
    'bot_token' => env('METRICS_TELEGRAM_BOT_TOKEN'),
    'chat_id' => env('METRICS_TELEGRAM_CHAT_ID'),
    'grafana_url' => env('METRICS_GRAFANA_URL'),
    'scrape_token' => env('METRICS_SCRAPE_TOKEN'),
    'prices' => json_decode(env('METRICS_AI_PRICES', '{}'), true, flags: JSON_THROW_ON_ERROR),
];
