<?php

declare(strict_types=1);

return [
    'new-event-connection' => env('NEW_EVENT_CONNECTION', env('QUEUE_CONNECTION')),
    'new-event-queue' => env('NEW_EVENT_QUEUE', env('IHUB_DEPLOYMENT') ? 'ihub.system' : null),
    'supervisor-connection' => env('SUPERVISOR_CONNECTION', env('QUEUE_CONNECTION')),
    'supervisor-queue' => env('SUPERVISOR_QUEUE', env('IHUB_DEPLOYMENT') ? 'ihub.system' : null),
];
