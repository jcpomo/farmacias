<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentTemperatureLog;
use App\Models\User;
use App\Notifications\Shipments\ShipmentAssignedNotification;
use App\Notifications\Shipments\ShipmentDeliveredNotification;
use App\Notifications\Shipments\ShipmentDepartedNotification;
use App\Notifications\Shipments\ShipmentFailedNotification;
use App\Notifications\Shipments\ShipmentNotification;
use App\Notifications\Shipments\ShipmentReturnedNotification;
use App\Notifications\Shipments\ShipmentSnapshot;
use App\Notifications\Shipments\ShipmentTemperatureNotification;
use App\Support\Notifications\BellData;
use App\Support\Shipments\TemperatureRanges;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use InvalidArgumentException;

/**
 * Único punto que decide los destinatarios de los avisos de albaranes (hito 6A, §2 y §4.3): la asignación va al
 * conductor y el resto a quien creó el albarán; nunca a quien hizo la acción, a inactivos o borrados, ni a quien ya
 * no ve el albarán (shipments.view y Shipment::isVisibleTo, como ShipmentPolicy::view). Se llama dentro de la
 * transacción del flujo: los avisos van con afterCommit y no salen si se deshace.
 */
final class ShipmentNotifier
{
    public const ASSIGNED = 'shipment.assigned';

    public const DEPARTED = 'shipment.departed';

    public const DELIVERED = 'shipment.delivered';

    public const FAILED = 'shipment.failed';

    public const RETURNED = 'shipment.returned';

    public const TEMPERATURE_OUT_OF_RANGE = 'shipment.temperature_out_of_range';

    public const KINDS = [self::ASSIGNED, self::DEPARTED, self::DELIVERED, self::FAILED, self::RETURNED, self::TEMPERATURE_OUT_OF_RANGE];

    private const READING_REQUIRED = 'El aviso de temperatura necesita la lectura.';

    public function __construct(private readonly TenantContext $context) {}

    public function notify(Shipment $shipment, string $kind, User $actor, ?ShipmentTemperatureLog $reading = null): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Tipo de aviso de albarán desconocido: {$kind}.");
        }

        if ($kind === self::TEMPERATURE_OUT_OF_RANGE && $reading === null) {
            throw new InvalidArgumentException(self::READING_REQUIRED);
        }

        $recipient = $this->recipient($shipment, $kind === self::ASSIGNED ? $shipment->driver_id : $shipment->created_by, $actor);

        if ($recipient === null) {
            return;
        }

        NotificationFacade::send([$recipient], $this->build($shipment, $kind, $actor, $reading));
    }

    private function recipient(Shipment $shipment, ?int $userId, User $actor): ?User
    {
        if ($userId === null || $userId === $actor->id) {
            return null;
        }

        // Sin borrados (SoftDeletes) ni inactivos.
        $user = User::query()->inCurrentTenant()->where('active', true)->find($userId);

        if ($user === null || ! $user->checkPermissionTo('shipments.view') || ! $shipment->isVisibleTo($user)) {
            return null;
        }

        return $user;
    }

    private function build(Shipment $shipment, string $kind, User $actor, ?ShipmentTemperatureLog $reading): ShipmentNotification
    {
        $tenantId = $this->context->id();
        $snapshot = ShipmentSnapshot::of($shipment);
        $by = BellData::actor($actor);

        return match ($kind) {
            self::ASSIGNED => new ShipmentAssignedNotification($tenantId, $snapshot, $by),
            self::DEPARTED => new ShipmentDepartedNotification($tenantId, $snapshot, $by),
            self::DELIVERED => new ShipmentDeliveredNotification($tenantId, $snapshot, $by),
            self::FAILED => new ShipmentFailedNotification($tenantId, $snapshot, $by),
            self::RETURNED => new ShipmentReturnedNotification($tenantId, $snapshot, $by),
            self::TEMPERATURE_OUT_OF_RANGE => $this->temperature($tenantId, $snapshot, $by, $reading ?? throw new InvalidArgumentException(self::READING_REQUIRED)),
            default => throw new InvalidArgumentException("Tipo de aviso de albarán sin clase: {$kind}."),
        };
    }

    /**
     * @param  array{id: int, name: string}  $by
     */
    private function temperature(int $tenantId, ShipmentSnapshot $snapshot, array $by, ShipmentTemperatureLog $reading): ShipmentTemperatureNotification
    {
        return new ShipmentTemperatureNotification(
            $tenantId,
            $snapshot,
            $by,
            TemperatureRanges::LABELS[$reading->cooler_type],
            TemperatureRanges::formatCelsius((float) $reading->temp_celsius),
            TemperatureRanges::describe($reading->cooler_type),
        );
    }
}
