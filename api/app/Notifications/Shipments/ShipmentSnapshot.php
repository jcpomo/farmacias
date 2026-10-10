<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Models\Shipment;
use Illuminate\Support\Carbon;

/**
 * Datos ya resueltos de un albarán para sus avisos (no el modelo): el job se ejecuta después del commit y, si el
 * cliente se ha purgado, SetTenantContext lo descarta sin tocar la base de datos.
 */
final readonly class ShipmentSnapshot
{
    public function __construct(
        public int $id,
        public string $code,
        public string $pharmacyName,
        public string $centerName,
        public ?Carbon $scheduledAt,
    ) {}

    public static function of(Shipment $shipment): self
    {
        // Se recargan: la edición pudo cambiar la farmacia o el centro.
        $shipment->load(['pharmacy', 'center']);

        return new self(
            $shipment->id,
            $shipment->code,
            (string) $shipment->pharmacy?->name,
            (string) $shipment->center?->nombre_centro,
            $shipment->scheduled_at,
        );
    }

    /**
     * «ALB-2026-0007 · Residencia Los Olivos»; sin centro, solo el código.
     */
    public function label(): string
    {
        return $this->centerName === '' ? $this->code : "{$this->code} · {$this->centerName}";
    }
}
