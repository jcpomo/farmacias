<?php

declare(strict_types=1);

return [
    'front_url' => rtrim((string) env('FRONT_URL', 'http://localhost:3000'), '/'),
    // Zona horaria para mostrar fechas al usuario (informes); la de la app sigue siendo UTC.
    'display_timezone' => env('GESFAR_DISPLAY_TIMEZONE', 'Europe/Madrid'),
    'demo_notify_email' => env('DEMO_NOTIFY_EMAIL'),
    // Secreto compartido con el servidor de la web (hito 8): con él, la API acepta la IP del navegador que reenvía
    // la web en X-Gesfar-Client-Ip (App\Support\Http\ClientIp). Vacío = se ignora la cabecera.
    // Sin espacios ni saltos de línea al final (como la web): un valor pegado con ellos no debe romper hash_equals.
    'internal_proxy_secret' => trim((string) env('INTERNAL_PROXY_SECRET', '')) ?: null,
    // Contraseña común de los usuarios de StagingDemoSeeder (solo staging).
    'staging_demo_password' => env('STAGING_DEMO_PASSWORD'),
    // Verificación en dos pasos obligatoria (TwoFactorPolicy): desactivada por decisión del 2026-10-14; es opcional
    // para todos. Con true vuelve a exigirse al Super-administrador, al Titular y a quien tiene `roles.manage`.
    'two_factor_enforced' => false,
    'superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'name' => env('SUPERADMIN_NAME'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],
];
