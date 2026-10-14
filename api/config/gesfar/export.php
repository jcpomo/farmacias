<?php

declare(strict_types=1);

return [
    // Exportación de un cliente (hito 7, §4.4): ZIP cifrado con age, para portabilidad (RGPD) y antes de purgarlo.
    'age_binary' => env('AGE_BINARY', 'age'),
    // Clave pública de age (age1…). La privada nunca está en el servidor (runbook de claves).
    'age_recipient' => env('EXPORT_AGE_RECIPIENT'),
    // Disco de destino (config/filesystems.php): en producción, el bucket de copias, bajo exports/.
    'disk' => 'exports',
    // gesfar:purge-tenants (y el borrado forzado de la plataforma) exportan antes de borrar. Por defecto solo en producción.
    'before_purge' => (bool) env('EXPORT_BEFORE_PURGE', env('APP_ENV') === 'production'),
    'timeout' => 900,
];
