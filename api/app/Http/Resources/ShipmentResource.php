<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\ShipmentTemperatureLog;
use App\Models\User;
use App\Support\Shipments\ShipmentAbilities;
use App\Support\Shipments\TemperatureRanges;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ficha del albarán (contrato del hito 5). Usar siempre ShipmentResource::detail(), que carga las relaciones.
 * `abilities` y el email del conductor dependen de quien consulta.
 *
 * @mixin Shipment
 */
class ShipmentResource extends JsonResource
{
    public static function detail(Shipment $shipment): self
    {
        $shipment->load([
            'pharmacy', 'center', 'driver', 'creator', 'items', 'signature',
            'temperatureLogs.recorder', 'photos.uploader', 'statusHistory.changer',
        ]);

        return new self($shipment);
    }

    /**
     * @return array{id: int, name: string}|null
     */
    public static function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => trim($user->name.' '.$user->last_name)];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        assert($viewer instanceof User);
        $shipment = $this->resource;
        assert($shipment instanceof Shipment);
        $pharmacy = $shipment->pharmacy;
        assert($pharmacy instanceof Pharmacy);
        $center = $shipment->center;
        $driver = $shipment->driver;
        $signature = $shipment->signature;

        return [
            'id' => $shipment->id,
            'uuid' => $shipment->uuid,
            'code' => $shipment->code,
            'type' => $shipment->type,
            'status' => $shipment->status,
            'pharmacy' => ['id' => $pharmacy->id, 'name' => $pharmacy->name],
            'center' => $center === null ? null : [
                'id' => $center->id,
                'name' => $center->nombre_centro,
                'address' => $center->getAttribute('direccion'),
                'city' => $center->ciudad,
            ],
            // Los emails son datos personales: solo con users.view (como los técnicos de un centro).
            'driver' => $driver === null ? null : [
                'id' => $driver->id,
                'name' => trim($driver->name.' '.$driver->last_name),
                ...($viewer->checkPermissionTo('users.view') ? ['email' => $driver->email] : []),
            ],
            'scheduled_at' => $shipment->scheduled_at?->toIso8601String(),
            'departed_at' => $shipment->departed_at?->toIso8601String(),
            'arrived_at' => $shipment->arrived_at?->toIso8601String(),
            'completed_at' => $shipment->completed_at?->toIso8601String(),
            'num_packages' => $shipment->num_packages,
            'num_containers' => $shipment->num_containers,
            'container_serials' => $shipment->container_serials,
            'has_food_box' => $shipment->has_food_box,
            'has_diapers' => $shipment->has_diapers,
            'other_products' => $shipment->other_products,
            'documentation_included' => $shipment->documentation_included,
            'has_room_cooler' => $shipment->has_room_cooler,
            'room_cooler_serial' => $shipment->room_cooler_serial,
            'has_cold_chain_cooler' => $shipment->has_cold_chain_cooler,
            'cold_chain_cooler_serial' => $shipment->cold_chain_cooler_serial,
            'notes' => $shipment->notes,
            'items' => $shipment->items->map(fn (ShipmentItem $item): array => [
                'id' => $item->id,
                'position' => $item->position,
                'name' => $item->name,
                'national_code' => $item->national_code,
                'quantity' => $item->quantity,
                'batch' => $item->batch,
                'expiry_date' => $item->expiry_date?->format('Y-m-d'),
                'requires_cold_chain' => $item->requires_cold_chain,
                'is_returned' => $item->is_returned,
                'return_reason' => $item->return_reason,
                'notes' => $item->notes,
            ])->values()->all(),
            'temperature_logs' => $shipment->temperatureLogs->map(fn (ShipmentTemperatureLog $log): array => [
                'id' => $log->id,
                'cooler_type' => $log->cooler_type,
                'temp_celsius' => (float) $log->temp_celsius,
                'recorded_at' => $log->recorded_at->toIso8601String(),
                'is_out_of_range' => $log->is_out_of_range,
                'source' => $log->source,
                'recorded_by' => self::person($log->recorder),
                'notes' => $log->notes,
            ])->values()->all(),
            'temperature_ranges' => TemperatureRanges::all(),
            'signature' => $signature === null ? null : [
                'signer_name' => $signature->signer_name,
                'signer_id_document' => $signature->signer_id_document,
                'signed_at' => $signature->signed_at->toIso8601String(),
                'file_id' => $signature->file_id,
            ],
            'photos' => $shipment->photos->map(fn (File $photo): array => [
                'id' => $photo->id,
                'file_id' => $photo->id,
                'original_name' => $photo->original_name,
                'created_at' => $photo->created_at?->toIso8601String(),
                'uploaded_by' => self::person($photo->uploader),
            ])->values()->all(),
            'status_history' => $shipment->statusHistory->map(fn (ShipmentStatusHistory $row): array => [
                'id' => $row->id,
                'from_status' => $row->from_status,
                'to_status' => $row->to_status,
                'reason' => $row->reason,
                'changed_at' => $row->changed_at->toIso8601String(),
                'changed_by' => self::person($row->changer),
            ])->values()->all(),
            'abilities' => ShipmentAbilities::for($shipment, $viewer),
            'created_by' => self::person($shipment->creator),
            'created_at' => $shipment->created_at?->toIso8601String(),
            'updated_at' => $shipment->updated_at?->toIso8601String(),
            'deleted_at' => $shipment->deleted_at?->toIso8601String(),
        ];
    }
}
