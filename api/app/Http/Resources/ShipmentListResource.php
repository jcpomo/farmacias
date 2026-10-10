<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Pharmacy;
use App\Models\Shipment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de albaranes. Necesita `pharmacy`, `center` y `driver` cargados y `items_count` (withCount).
 *
 * @mixin Shipment
 */
class ShipmentListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pharmacy = $this->pharmacy;
        assert($pharmacy instanceof Pharmacy);
        $center = $this->center;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'code' => $this->code,
            'type' => $this->type,
            'status' => $this->status,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'pharmacy' => ['id' => $pharmacy->id, 'name' => $pharmacy->name],
            'center' => $center === null ? null : ['id' => $center->id, 'name' => $center->nombre_centro],
            'driver' => ShipmentResource::person($this->driver),
            'items_count' => (int) $this->items_count,
            'created_at' => $this->created_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
