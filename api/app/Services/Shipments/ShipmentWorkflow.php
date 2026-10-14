<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\File;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Shipments\OccurredAt;
use App\Support\Shipments\ShipmentStateMachine;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Acciones sobre el estado de un albarán (hito 5, §3.2). Cada una vuelve a leer la fila con lockForUpdate dentro de la
 * transacción y revalida el estado con ShipmentStateMachine: el modelo de la ruta pudo quedarse viejo.
 */
final class ShipmentWorkflow
{
    /** Evento de auditoría de cada acción (hito 6C, §3.3). */
    public const EVENTS = [
        'publish' => 'shipment.published',
        'depart' => 'shipment.departed',
        'deliver' => 'shipment.delivered',
        'fail' => 'shipment.failed',
        'return' => 'shipment.returned',
        'cancel' => 'shipment.cancelled',
    ];

    public function __construct(
        private readonly TenantLock $lock,
        private readonly DriverEligibility $drivers,
        private readonly ShipmentEvidence $evidence,
        private readonly ShipmentNotifier $notifier,
    ) {}

    /**
     * Borrador → pendiente. Exige un conductor que pueda hacer el reparto (activo, con shipments.deliver y con la
     * farmacia) y le avisa (campana y email, en cola, después del commit). Bloquea antes el cliente: desactivar o borrar
     * al conductor (UserService) también lo bloquea.
     */
    public function publish(Shipment $shipment, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $this->lock->acquire();

            $published = $this->transition($shipment, 'publish', $actor, null, function (Shipment $locked): void {
                if ($locked->driver_id === null) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::MISSING]]);
                }

                if (! $this->drivers->canDeliver($locked->driver_id, $locked->pharmacy_id)) {
                    throw ValidationException::withMessages(['driver_id' => [DriverEligibility::NOT_ASSIGNABLE]]);
                }
            });

            $this->notifier->notify($published, ShipmentNotifier::ASSIGNED, $actor);

            return $published;
        });
    }

    /**
     * Pendiente → en ruta. departed_at = occurred_at (o ahora); una lectura por cada nevera que lleva.
     */
    public function depart(Shipment $shipment, User $actor, ?string $occurredAt, ?float $roomTemp, ?float $coldChainTemp): Shipment
    {
        return $this->transition($shipment, 'depart', $actor, null, function (Shipment $locked) use ($actor, $occurredAt, $roomTemp, $coldChainTemp): void {
            $at = OccurredAt::resolve($occurredAt, 'occurred_at');
            $this->evidence->logCoolerReadings($locked, $roomTemp, $coldChainTemp, $at, $actor);
            $locked->departed_at = $at;
        }, ShipmentNotifier::DEPARTED);
    }

    /**
     * En ruta → entregado. arrived_at y completed_at = occurred_at (no antes de la salida); firma en files, lecturas de
     * las neveras y foto opcional. Las filas se deshacen con la transacción; los ficheros ya escritos se borran aquí.
     */
    public function deliver(Shipment $shipment, User $actor, Delivery $delivery): Shipment
    {
        /** @var list<File> $stored */
        $stored = [];

        try {
            return $this->transition($shipment, 'deliver', $actor, null, function (Shipment $locked) use ($actor, $delivery, &$stored): void {
                $at = OccurredAt::resolve($delivery->occurredAt, 'occurred_at', $locked->departed_at, 'La entrega no puede ser anterior a la salida.');
                $this->evidence->logCoolerReadings($locked, $delivery->roomTemp, $delivery->coldChainTemp, $at, $actor);

                if ($delivery->photo !== null) {
                    $this->evidence->assertCanAddPhoto($locked);
                }

                $stored[] = $this->evidence->storeSignature($locked, $delivery->signaturePng, $delivery->signerName, $delivery->signerIdDocument, $at, $actor);

                if ($delivery->photo !== null) {
                    $stored[] = $this->evidence->storePhoto($locked, $delivery->photo, $actor);
                }

                $locked->forceFill(['arrived_at' => $at, 'completed_at' => $at]);
            }, ShipmentNotifier::DELIVERED);
        } catch (Throwable $e) {
            foreach ($stored as $file) {
                Storage::disk($file->disk)->delete($file->path);
            }

            throw $e;
        }
    }

    public function fail(Shipment $shipment, User $actor, string $reason): Shipment
    {
        return $this->transition($shipment, 'fail', $actor, $reason, null, ShipmentNotifier::FAILED);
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
        }, ShipmentNotifier::RETURNED);
    }

    public function cancel(Shipment $shipment, User $actor, ?string $reason): Shipment
    {
        return $this->transition($shipment, 'cancel', $actor, $reason);
    }

    /**
     * Esqueleto común: fila bloqueada → transición válida desde el estado ACTUAL (si no, 422 INVALID_TRANSITION) →
     * efectos de la acción → estado, autor y cierre → historial → aviso (hito 6A), todo en la misma transacción: el
     * aviso va con afterCommit y no sale si algo se deshace. Un estado final sin completed_at lo cierra ahora.
     *
     * @param  (callable(Shipment): void)|null  $apply
     * @param  string|null  $notice  uno de ShipmentNotifier::KINDS
     */
    private function transition(Shipment $shipment, string $action, User $actor, ?string $reason, ?callable $apply = null, ?string $notice = null): Shipment
    {
        return DB::transaction(function () use ($shipment, $action, $actor, $reason, $apply, $notice): Shipment {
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
            // El motivo no se audita (queda en el historial del albarán).
            Audit::record(self::EVENTS[$action], $locked, [
                'status' => ['old' => Shipment::STATUS_LABELS[$from], 'new' => Shipment::STATUS_LABELS[$to]],
            ], $actor);

            if ($notice !== null) {
                $this->notifier->notify($locked, $notice, $actor);
            }

            return $locked;
        });
    }
}
