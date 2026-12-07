<?php

return [
    // Owners allowed to call the installation's external integrations from the editor.
    'integration_operators' => array_filter(array_map('trim', explode(',', (string) env('WORKFLOW_INTEGRATION_OPERATORS', '')))),
    'access_admins' => array_filter(array_map('trim', explode(',', (string) env('WORKFLOW_ACCESS_ADMIN_UUIDS', '')))),
    'template_admins' => array_filter(array_map('trim', explode(',', (string) env('WORKFLOW_TEMPLATE_ADMIN_UUIDS', env('BILLING_ADMIN_UUIDS', ''))))),
];
