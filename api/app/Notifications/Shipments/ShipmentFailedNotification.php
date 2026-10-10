<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Entrega fallida: a quien creó el albarán, campana y email (hito 6A, §3). El motivo no viaja: es texto libre y puede
 * contener datos de salud.
 */
final class ShipmentFailedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::FAILED;
    }

    public function title(): string
    {
        return 'Entrega fallida';
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Entrega fallida: {$this->shipment->code}", [
            "No se ha podido entregar el albarán {$this->shipment->code}.",
            ...$this->centerLine(),
        ]);
    }
}
