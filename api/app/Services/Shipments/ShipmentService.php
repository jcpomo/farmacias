<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentStatusHistory;
use App\Models\User;
use App\Support\Shipments\ShipmentCodes;
use App\Support\Shipments\ShipmentStateMachine;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Alta y edición de albaranes (hito 5, §3.3). Ambas bloquean el cliente (TenantLock): el conductor se valida contra el
 * estado actual, a la vez que desactivar o borrar usuarios, y borrar centros y farmacias, que también lo bloquean.
 */
final class ShipmentService
{
    public const PENDING_NEEDS_DRIVER = 'Un albarán pendiente debe tener conductor.';

    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
        private readonly ShipmentWorkflow $workflow,
        private readonly DriverNotifier $notifier,
    ) {}

    /**
     * Crea un borrador (historial null → draft) y, con $publish, lo publica en la misma transacción. El código se
     * genera dentro de la transacción: si algo falla, el número no se consume.
     *
     * @param  array<string, mixed>  $attributes  SaveShipmentRequest::shipmentAttributes()
     * @param  list<array<string, mixed>>  $items  SaveShipmentRequest::itemRows()
     */
    public function create(array $attributes, array $items, bool $publish, User $actor): Shipment
    {
        return DB::transaction(function () use ($attributes, $items, $publish, $actor): Shipment {
            $this->lock->acquire();
            $this->assertDriver($attributes, null, $actor);

            $shipment = new Shipment($attributes);
            $shipment->forceFill([
                'uuid' => (string) Str::uuid(),
                'code' => ShipmentCodes::next(),
                'status' => Shipment::STATUS_DRAFT,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ])->save();
            $this->syncItems($shipment, $items);
            ShipmentStatusHistory::record($shipment, null, Shipment::STATUS_DRAFT, $actor, null);

            return $publish ? $this->workflow->publish($shipment, $actor) : $shipment->refresh();
        });
    }

    /**
     * Edición con el cuerpo completo, solo en borrador o pendiente (si no, 422 INVALID_TRANSITION). En pendiente no se
     * puede quitar el conductor. Con $publish, publica un borrador en la misma transacción.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     */
    public function update(Shipment $shipment, array $attributes, array $items, bool $publish, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $attributes, $items, $publish, $actor): Shipment {
            $this->lock->acquire();
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            ShipmentStateMachine::assertEditable($locked->status);

            if ($locked->status === Shipment::STATUS_PENDING && ($attributes['driver_id'] ?? null) === null) {
                throw ValidationException::withMessages(['driver_id' => [self::PENDING_NEEDS_DRIVER]]);
            }

            $this->assertDriver($attributes, $locked, $actor);
            // Solo un pendiente avisa al cambiar de conductor; un borrador avisa al publicarse.
            $reassigned = $locked->status === Shipment::STATUS_PENDING && $locked->driver_id !== $attributes['driver_id'];
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $this->syncItems($locked, $items);

            if ($publish && $locked->status === Shipment::STATUS_DRAFT) {
                return $this->workflow->publish($locked, $actor);
            }

            $locked->refresh();

            if ($reassigned) {
                $this->notifier->assigned($locked);
            }

            return $locked;
        });
    }

    /**
     * Un conductor NUEVO debe poder asignarlo quien edita (DriverEligibility::canAssign). Si el conductor no cambia, no
     * se revalida (quien edita puede no verlo), salvo que cambie la farmacia: entonces debe poder repartir para ella.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assertDriver(array $attributes, ?Shipment $current, User $actor): void
    {
        $driverId = $attributes['driver_id'] ?? null;

        if (! is_int($driverId)) {
            return;
        }

        $pharmacyId = (int) $attributes['pharmacy_id'];

        $valid = match (true) {
            $current === null || $current->driver_id !== $driverId => $this->drivers->canAssign($driverId, $pharmacyId, $actor),
            $current->pharmacy_id !== $pharmacyId => $this->drivers->canDeliver($driverId, $pharmacyId),
            default => true,
        };

        if (! $valid) {
            throw ValidationException::withMessages(['driver_id' => [DriverEligibility::NOT_ASSIGNABLE]]);
        }
    }

    /**
     * Sustituye la lista entera: con id actualiza (ya validado como de este albarán), sin id crea y lo que falta se borra.
     * La posición es el índice en la lista recibida.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(Shipment $shipment, array $items): void
    {
        $kept = [];

        foreach ($items as $position => $row) {
            $id = $row['id'] ?? null;
            $item = (is_int($id) ? $shipment->items()->whereKey($id)->first() : null) ?? $shipment->items()->make();
            $item->fill([...Arr::except($row, ['id']), 'position' => $position])->save();
            $kept[] = $item->id;
        }

        $shipment->items()->whereKeyNot($kept)->delete();
    }
}
