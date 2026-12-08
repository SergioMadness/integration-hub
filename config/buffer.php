<?php

declare(strict_types=1);

if (env('IHUB_DEPLOYMENT', false)) {
    $capacityChecks = env('IHUB_BUFFER_BITRIX_ENABLED', false);
    $managers = array_values(array_filter(array_map('trim', explode(',', (string) env('IHUB_BUFFER_MANAGER_IDS', ''))), 'strlen'));
    $url = trim((string) env('IHUB_BUFFER_BITRIX_URL'));
    $hook = trim((string) env('IHUB_BUFFER_BITRIX_HOOK'));
    if ($capacityChecks && ($url === '' || $hook === '' || $managers === [] || ! array_all($managers, fn (string $id): bool => ctype_digit($id) && (int) $id > 0))) {
        throw new InvalidArgumentException('Bitrix capacity checks require IHUB_BUFFER_BITRIX_URL, IHUB_BUFFER_BITRIX_HOOK and positive IHUB_BUFFER_MANAGER_IDS.');
    }

    return [
        'capacity_checks' => $capacityChecks,
        'managers' => array_map('intval', $managers),
        'interval' => (string) env('IHUB_BUFFER_INTERVAL', ''),
        'bitrix' => ['url' => $url, 'hook' => $hook],
    ];
}

return [
    'managers' => [65, 67, 21, 85, 59, 51, 79, 77, 116, 55, 31, 29, 27, 33, 35, 37, 41, 43, 45, 93, 91],
    'interval' => '9:30-21:00',
    'bitrix' => [
        'url' => 'citybusinessschool.bitrix24.ru',
        'hook' => env('IHUB_LEGACY_BITRIX_HOOK'),
    ],
    /*    'filter'   => [
        'utmSource' => [
            'google',
            'yandex_direct',
        ],
    ],
*/
];
