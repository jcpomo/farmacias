<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class TrialEndingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $daysLeft, public readonly Carbon $trialEndsAt)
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
            ->subject($this->daysLeft === 1 ? 'Te queda 1 día de prueba en Gesfar' : "Te quedan {$this->daysLeft} días de prueba en Gesfar")
            ->line('Activa tu suscripción para seguir usando Gesfar sin interrupciones.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }
}
