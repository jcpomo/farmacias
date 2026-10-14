<?php

declare(strict_types=1);

return [
    'front_url' => rtrim((string) env('FRONT_URL', 'http://localhost:3000'), '/'),
    // Zona horaria para mostrar fechas al usuario (informes); la de la app sigue siendo UTC.
    'display_timezone' => env('GESFAR_DISPLAY_TIMEZONE', 'Europe/Madrid'),
    'demo_notify_email' => env('DEMO_NOTIFY_EMAIL'),
    // Contraseña común de los usuarios de StagingDemoSeeder (solo staging).
    'staging_demo_password' => env('STAGING_DEMO_PASSWORD'),
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'name' => env('SUPERADMIN_NAME'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],
];
