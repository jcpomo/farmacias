<?php

declare(strict_types=1);

return [
    // Proxies de confianza (hito 7, §3.3): el rango de la red Docker de Traefik, separado por comas (p. ej. 172.18.0.0/16).
    // Vacío = no se confía en ninguna cabecera X-Forwarded-*. El middleware TrustProxies lo lee en cada petición.
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
