<?php

declare(strict_types=1);

namespace App\Notifications\Centers;

use App\Jobs\Middleware\SetTenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Enlace de la invitación pública, a la dirección del centro (ruta bajo demanda: el centro no es usuario).
 */
class CenterInvitationMail extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $tenantId,
        public readonly string $tenantName,
        public readonly string $url,
        public readonly Carbon $expiresAt,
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
     * Se ejecuta en la cola dentro del cliente que invita; si el cliente se ha purgado, se descarta.
     *
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->tenantName} te invita a completar la ficha de tu centro")
            ->greeting('Hola')
            ->line("{$this->tenantName} usa Gesfar para organizar la atención farmacéutica de los centros que atiende y te pide que completes la ficha de tu centro.")
            ->line('No necesitas usuario ni contraseña: basta con el enlace.')
            ->action('Completar la ficha', $this->url)
            ->line('El enlace es personal y caduca el '.$this->expiresAt->copy()->timezone('Europe/Madrid')->format('d/m/Y').'. Si caduca, pide a la farmacia uno nuevo.');
    }
}
