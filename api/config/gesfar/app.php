<?php

declare(strict_types=1);

return [
    'front_url' => rtrim((string) env('FRONT_URL', 'http://localhost:3000'), '/'),
    'demo_notify_email' => env('DEMO_NOTIFY_EMAIL'),
    'files_disk' => env('GESFAR_FILES_DISK', 'local'),
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'name' => env('SUPERADMIN_NAME'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],
];
