<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Devolución registrada: a quien creó el albarán, campana y email (hito 6A, §3). Sin el motivo.
 */
final class ShipmentReturnedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::RETURNED;
    }

    public function title(): string
    {
        return 'Devolución registrada';
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Devolución registrada: {$this->shipment->code}", [
            "Se ha registrado la devolución del albarán {$this->shipment->code}.",
            ...$this->centerLine(),
        ]);
    }
}
