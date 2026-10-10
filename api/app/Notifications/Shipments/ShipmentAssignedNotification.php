<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Aviso al conductor de un albarán publicado o reasignado (hito 5, §3.5; hito 6A, §3). Mantiene el asunto y el
 * contenido del aviso de asignación del hito 5.
 */
final class ShipmentAssignedNotification extends ShipmentNotification
{
    public function kind(): string
    {
        return ShipmentNotifier::ASSIGNED;
    }

    public function title(): string
    {
        return 'Nuevo albarán asignado';
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $scheduled = $this->shipment->scheduledAt === null
            ? 'Sin fecha programada'
            : 'Fecha programada: '.$this->shipment->scheduledAt->copy()->timezone((string) config('gesfar.app.display_timezone'))->format('d/m/Y H:i');

        return $this->mail("Nuevo albarán asignado: {$this->shipment->code}", [
            "Se te ha asignado el albarán {$this->shipment->code}.",
            "Farmacia: {$this->shipment->pharmacyName}",
            ...$this->centerLine(),
            $scheduled,
        ]);
    }
}
