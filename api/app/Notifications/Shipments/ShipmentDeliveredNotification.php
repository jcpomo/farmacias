<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;

/**
 * Entrega registrada: a quien creó el albarán, solo campana (hito 6A, §3).
 */
final class ShipmentDeliveredNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::DELIVERED;
    }

    public function title(): string
    {
        return 'Albarán entregado';
    }

    protected function sendsMail(): bool
    {
        return false;
    }
}
