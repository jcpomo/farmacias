<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Support\Notifications\BellData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

class TrialEndingNotification extends BillingNotification
{
    public function __construct(public readonly int $daysLeft, public readonly Carbon $trialEndsAt)
    {
        parent::__construct();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->bellAndMail($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->daysLeft === 1 ? 'Te queda 1 día de prueba en Gesfar' : "Te quedan {$this->daysLeft} días de prueba en Gesfar")
            ->line('Activa tu suscripción para seguir usando Gesfar sin interrupciones.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $left = $this->daysLeft === 1 ? 'Te queda 1 día de prueba.' : "Te quedan {$this->daysLeft} días de prueba.";

        return BellData::make('billing.trial_ending', 'Tu periodo de prueba termina pronto', "{$left} Activa tu suscripción para seguir usando Gesfar.", '/suscripcion', null, null);
    }
}
