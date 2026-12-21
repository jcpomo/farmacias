<?php

declare(strict_types=1);

return [
    // Destino de los avisos de errores (hito 8, §3.2). Vacío = solo se registran en error_reports, sin email.
    'alert_email' => env('ERROR_ALERT_EMAIL') ?: null,
    // Versión desplegada: la pone la imagen (ARG GIT_SHA del Dockerfile), no el compose.
    'release' => env('APP_RELEASE') ?: null,
    // Por huella: como mucho un email cada tantos minutos (el primero y uno resuelto que vuelve, al momento).
    'per_fingerprint_minutes' => 15,
    // Global, por origen: como mucho tantos emails por hora; al superarlo, un único email «Demasiados errores». La web
    // (ruta pública /client-errors) tiene su propio cupo: así no puede agotar el de la API, el worker y el scheduler.
    'global_per_hour' => ['api' => 20, 'web' => 5],
    // Huellas nuevas de la web por hora (todas las IP juntas); por encima, se suman a una huella fija de desbordamiento
    // en lugar de crear filas.
    'web_new_fingerprints_per_hour' => 50,
    // gesfar:prune-error-reports borra los errores que no se han visto en este plazo.
    'retention_days' => 90,
    // Contadores de los límites: caché de archivos local (config/cache.php), que funciona aunque la base caiga.
    'cache_store' => 'monitoring',
    // GET /up vigila la marca del scheduler (hito 8, §3.5; App\Support\Monitoring\SchedulerHeartbeat). Activa en los
    // compose de Dokploy; en local, sin `php artisan schedule:work`, avisaría siempre.
    'scheduler_heartbeat_check' => (bool) env('SCHEDULER_HEARTBEAT_CHECK', false),
    // Conexión de base de datos del registro (null = la de por defecto). Las pruebas la cambian para simular la base caída.
    'connection' => null,
];
