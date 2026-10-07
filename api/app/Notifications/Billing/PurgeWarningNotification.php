<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class PurgeWarningNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $daysLeft, public readonly Carbon $purgeAt)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Los datos de tu cuenta de Gesfar se borrarán en {$this->daysLeft} días")
            ->line('Activa tu suscripción antes del '.$this->purgeAt->locale('es')->isoFormat('D [de] MMMM [de] YYYY').' para conservar tus datos. Después, el borrado es definitivo.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }
}
