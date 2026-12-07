<?php

return [
    'admins' => array_filter(array_map('trim', explode(',', (string) env('BILLING_ADMIN_UUIDS', '')))),
    'require_plan' => env('BILLING_REQUIRE_PLAN', false),
    'paycloud' => [
        'url' => env('BILLING_PAYCLOUD_URL'),
        'client_id' => env('BILLING_PAYCLOUD_CLIENT_ID'),
        'secret' => env('BILLING_PAYCLOUD_SECRET'),
    ],
];
