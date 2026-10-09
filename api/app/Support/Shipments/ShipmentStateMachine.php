<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use App\Exceptions\ApiException;
use App\Models\Shipment;

/**
 * Único sitio que conoce las transiciones de un albarán (hito 5, §3.2). La usan ShipmentWorkflow (que bloquea la fila y
 * revalida el estado dentro de la transacción) y ShipmentAbilities (botones de la ficha).
 */
final class ShipmentStateMachine
{
    /** Acción → estados de origen y estado de destino. */
    public const TRANSITIONS = [
        'publish' => ['from' => [Shipment::STATUS_DRAFT], 'to' => Shipment::STATUS_PENDING],
        'depart' => ['from' => [Shipment::STATUS_PENDING], 'to' => Shipment::STATUS_IN_TRANSIT],
        'deliver' => ['from' => [Shipment::STATUS_IN_TRANSIT], 'to' => Shipment::STATUS_DELIVERED],
        'fail' => ['from' => [Shipment::STATUS_IN_TRANSIT], 'to' => Shipment::STATUS_FAILED],
        'return' => ['from' => [Shipment::STATUS_IN_TRANSIT], 'to' => Shipment::STATUS_RETURNED],
        'cancel' => ['from' => [Shipment::STATUS_DRAFT, Shipment::STATUS_PENDING], 'to' => Shipment::STATUS_CANCELLED],
    ];

    public const NOT_EDITABLE = 'Solo se pueden editar albaranes en borrador o pendientes.';

    private const ACTION_LABELS = [
        'publish' => 'publicar',
        'depart' => 'registrar la salida de',
        'deliver' => 'entregar',
        'fail' => 'marcar como fallido',
        'return' => 'registrar la devolución de',
        'cancel' => 'cancelar',
    ];

    private const EDITABLE = [Shipment::STATUS_DRAFT, Shipment::STATUS_PENDING];

    public static function can(string $action, string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$action]['from'] ?? [], true);
    }

    /**
     * Estado de destino de la acción desde $status, o 422 INVALID_TRANSITION.
     */
    public static function target(string $action, string $status): string
    {
        if (! self::can($action, $status)) {
            $label = Shipment::STATUS_LABELS[$status] ?? $status;

            throw ApiException::invalidTransition('No se puede '.self::ACTION_LABELS[$action]." un albarán en estado «{$label}».");
        }

        return self::TRANSITIONS[$action]['to'];
    }

    public static function isFinal(string $status): bool
    {
        return in_array($status, Shipment::FINAL_STATUSES, true);
    }

    public static function isEditable(string $status): bool
    {
        return in_array($status, self::EDITABLE, true);
    }

    public static function assertEditable(string $status): void
    {
        if (! self::isEditable($status)) {
            throw ApiException::invalidTransition(self::NOT_EDITABLE);
        }
    }
}
