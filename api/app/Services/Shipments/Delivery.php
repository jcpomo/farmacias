<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use Illuminate\Http\UploadedFile;

/**
 * Datos de la entrega ya validados (DeliverShipmentRequest::delivery()). signaturePng son los bytes de la imagen.
 */
final readonly class Delivery
{
    public function __construct(
        public ?string $occurredAt,
        public string $signerName,
        public ?string $signerIdDocument,
        public string $signaturePng,
        public ?float $roomTemp,
        public ?float $coldChainTemp,
        public ?UploadedFile $photo,
    ) {}
}
