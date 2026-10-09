<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedMail;
use App\Support\Tenancy\TenantContext;

/**
 * Único aviso del hito 5: email al conductor al publicar un albarán o al reasignarle uno pendiente. El resto de avisos
 * (salida, entrega, temperatura…) son del hito 6.
 */
final class DriverNotifier
{
    public function __construct(private readonly TenantContext $context) {}

    public function assigned(Shipment $shipment): void
    {
        $driver = $shipment->driver_id === null ? null : User::query()->inCurrentTenant()->find($shipment->driver_id);

        if ($driver === null) {
            return;
        }

        // Se recargan: la edición pudo cambiar la farmacia o el centro.
        $shipment->load(['pharmacy', 'center']);

        $driver->notify(new ShipmentAssignedMail(
            tenantId: $this->context->id(),
            shipmentId: $shipment->id,
            code: $shipment->code,
            pharmacyName: (string) $shipment->pharmacy?->name,
            centerName: (string) $shipment->center?->nombre_centro,
            scheduledAt: $shipment->scheduled_at,
        ));
    }
}
