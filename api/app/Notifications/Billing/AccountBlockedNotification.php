<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class AccountBlockedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Carbon $purgeAt)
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
            ->subject('Tu cuenta de Gesfar está bloqueada')
            ->line('La suscripción de tu farmacia no está activa y el acceso a Gesfar se ha bloqueado.')
            ->line('Si no la activas, todos los datos de tu cuenta se borrarán definitivamente el '.$this->purgeAt->locale('es')->isoFormat('D [de] MMMM [de] YYYY').'.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }
}
