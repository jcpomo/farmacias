<?php

declare(strict_types=1);

namespace App\Services\Files;

/**
 * Fichero ya escrito en el disco por FileStorage::put() y aún sin fila en `files` (la crea attach() dentro de la
 * transacción de quien lo sube).
 */
final readonly class PendingUpload
{
    public function __construct(
        public string $path,
        public string $originalName,
        public string $mime,
        public int $size,
    ) {}
}
