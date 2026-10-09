<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\User;
use App\Support\Shipments\ShipmentStateMachine;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acciones sobre el estado de un albarán (hito 5, §3.2). Cada una vuelve a leer la fila con lockForUpdate dentro de la
 * transacción y revalida el estado con ShipmentStateMachine: el modelo de la ruta pudo quedarse viejo.
 */
final class ShipmentWorkflow
{
    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
    ) {}

    /**
     * Borrador → pendiente. Exige un conductor que pueda hacer el reparto (activo, con shipments.deliver y con la
     * farmacia). Bloquea antes el cliente: desactivar o borrar al conductor (UserService) también lo bloquea.
     */
    public function publish(Shipment $shipment, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $this->lock->acquire();

            return $this->transition($shipment, 'publish', $actor, null, function (Shipment $locked): void {
                if ($locked->driver_id === null) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::MISSING]]);
                }

                if (! $this->drivers->canDeliver($locked->driver_id, $locked->pharmacy_id)) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::NOT_ASSIGNABLE]]);
                }
            });
        });
    }

    public function fail(Shipment $shipment, User $actor, string $reason): Shipment
    {
        return $this->transition($shipment, 'fail', $actor, $reason);
    }

    /**
     * En ruta → devuelto. Marca como devueltas las líneas indicadas (ya validadas como de este albarán) con el motivo.
     *
     * @param  list<int>  $itemIds
     */
    public function markReturned(Shipment $shipment, User $actor, string $reason, array $itemIds): Shipment
    {
        return $this->transition($shipment, 'return', $actor, $reason, function (Shipment $locked) use ($reason, $itemIds): void {
            if ($itemIds === []) {
                return;
            }

            $locked->items()->whereKey($itemIds)->get()
                ->each(fn (ShipmentItem $item) => $item->forceFill(['is_returned' => true, 'return_reason' => $reason])->save());
        });
    }

    public function cancel(Shipment $shipment, User $actor, ?string $reason): Shipment
    {
        return $this->transition($shipment, 'cancel', $actor, $reason);
    }

    /**
     * Esqueleto común: fila bloqueada → transición válida desde el estado ACTUAL (si no, 422 INVALID_TRANSITION) →
     * efectos de la acción → estado, autor y cierre → historial. Un estado final sin completed_at lo cierra ahora.
     *
     * @param  (callable(Shipment): void)|null  $apply
     */
    private function transition(Shipment $shipment, string $action, User $actor, ?string $reason, ?callable $apply = null): Shipment
    {
        return DB::transaction(function () use ($shipment, $action, $actor, $reason, $apply): Shipment {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $to = ShipmentStateMachine::target($action, $from);

            if ($apply !== null) {
                $apply($locked);
            }

            $locked->forceFill(['status' => $to, 'updated_by' => $actor->id]);

            if (ShipmentStateMachine::isFinal($to) && $locked->completed_at === null) {
                $locked->completed_at = now();
            }

            $locked->save();
            ShipmentStatusHistory::record($locked, $from, $to, $actor, $reason);

            return $locked;
        });
    }
}
