<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Jobs\Middleware\SetTenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Aviso al conductor de un albarán publicado o reasignado (hito 5, §3.5). Lleva datos ya resueltos (no modelos): se
 * envía después del commit y dentro del cliente (SetTenantContext); si el cliente se ha purgado, se descarta.
 */
class ShipmentAssignedMail extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $shipmentId,
        public readonly string $code,
        public readonly string $pharmacyName,
        public readonly string $centerName,
        public readonly ?Carbon $scheduledAt,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    public function url(): string
    {
        return (string) config('gesfar.app.front_url').'/albaranes/'.$this->shipmentId;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $scheduled = $this->scheduledAt === null
            ? 'Sin fecha programada'
            : 'Fecha programada: '.$this->scheduledAt->copy()->timezone((string) config('gesfar.app.display_timezone'))->format('d/m/Y H:i');

        return (new MailMessage)
            ->subject("Nuevo albarán asignado: {$this->code}")
            ->greeting('Hola')
            ->line("Se te ha asignado el albarán {$this->code}.")
            ->line("Farmacia: {$this->pharmacyName}")
            ->line("Centro: {$this->centerName}")
            ->line($scheduled)
            ->action('Ver albarán', $this->url());
    }
}
