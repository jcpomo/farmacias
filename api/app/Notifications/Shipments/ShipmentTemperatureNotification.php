<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Services\Shipments\ShipmentNotifier;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Lectura fuera de rango (salida, entrega o lectura suelta), un aviso por lectura (hito 6A, §3). La nevera, la lectura
 * y el rango llegan ya formateados desde ShipmentNotifier (rango vigente al marcar la lectura).
 */
final class ShipmentTemperatureNotification extends ShipmentNotification
{
    /**
     * @param  array{id: int, name: string}|null  $actor
     */
    public function __construct(
        int $tenantId,
        ShipmentSnapshot $shipment,
        ?array $actor,
        public readonly string $coolerLabel,
        public readonly string $reading,
        public readonly string $range,
    ) {
        parent::__construct($tenantId, $shipment, $actor);
    }

    public function kind(): string
    {
        return ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE;
    }

    public function title(): string
    {
        return 'Temperatura fuera de rango';
    }

    public function body(): string
    {
        return $this->shipment->label()." · {$this->coolerLabel}: {$this->reading} (rango {$this->range})";
    }

    protected function sendsMail(): bool
    {
        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail("Temperatura fuera de rango: {$this->shipment->code}", [
            "Se ha registrado una temperatura fuera de rango en el albarán {$this->shipment->code}.",
            ...$this->centerLine(),
            "{$this->coolerLabel}: {$this->reading} (rango {$this->range})",
        ]);
    }
}
