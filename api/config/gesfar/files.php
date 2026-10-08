<?php

declare(strict_types=1);

return [
    'max_kb' => (int) env('FILES_MAX_KB', 10240),
    'avatar_max_kb' => 2048,
    'url_ttl_minutes' => 5,
    // Se comparan con el MIME detectado por el CONTENIDO del fichero (finfo), nunca con la extensión.
    'mimes' => [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
    ],
    'avatar_mimes' => ['image/jpeg', 'image/png', 'image/webp'],
];
