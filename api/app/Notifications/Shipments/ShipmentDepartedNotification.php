<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;

/**
 * Salida registrada: a quien creó el albarán, solo campana (hito 6A, §3).
 */
final class ShipmentDepartedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::DEPARTED;
    }

    public function title(): string
    {
        return 'Albarán en ruta';
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
