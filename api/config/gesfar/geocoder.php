<?php

declare(strict_types=1);

return [
    // Instancia de Nominatim. La pública exige User-Agent propio y como máximo 1 petición por segundo.
    'url' => rtrim((string) env('GEOCODER_URL', 'https://nominatim.openstreetmap.org'), '/'),
    'timeout' => 5,
    'cache_days' => 30,
];
