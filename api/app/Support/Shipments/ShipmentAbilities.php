<?php

declare(strict_types=1);

namespace App\Support\Shipments;

use App\Models\Shipment;
use App\Models\User;

/**
 * `abilities` de la ficha (contrato del hito 5): permiso + estado + no borrado. En la papelera todo es false salvo el PDF.
 * No comprueba la visibilidad: quien recibe la ficha ya ve el albarán.
 */
final class ShipmentAbilities
{
    public const PERMISSIONS = [
        'update' => 'shipments.update',
        'delete' => 'shipments.delete',
        'publish' => 'shipments.publish',
        'depart' => 'shipments.depart',
        'deliver' => 'shipments.deliver',
        'fail' => 'shipments.fail',
        'return' => 'shipments.return',
        'cancel' => 'shipments.cancel',
        'add_temperature' => 'shipments.add_temperature',
        'add_photo' => 'shipments.add_photo',
        'download_pdf' => 'shipments.download_pdf',
    ];

    /**
     * @return array<string, bool>
     */
    public static function for(Shipment $shipment, User $viewer): array
    {
        $abilities = [];

        foreach (self::PERMISSIONS as $ability => $permission) {
            $abilities[$ability] = self::allowedByState($ability, $shipment) && $viewer->checkPermissionTo($permission);
        }

        return $abilities;
    }

    private static function allowedByState(string $ability, Shipment $shipment): bool
    {
        if ($ability === 'download_pdf') {
            return true;
        }

        if ($shipment->trashed()) {
            return false;
        }

        $status = $shipment->status;

        return match ($ability) {
            'update' => ShipmentStateMachine::isEditable($status),
            'delete' => $status === Shipment::STATUS_DRAFT || ShipmentStateMachine::isFinal($status),
            'add_temperature', 'add_photo' => ! ShipmentStateMachine::isFinal($status),
            default => ShipmentStateMachine::can($ability, $status),
        };
    }
}
