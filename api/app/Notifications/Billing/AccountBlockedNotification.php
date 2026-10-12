<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Support\Notifications\BellData;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

class AccountBlockedNotification extends BillingNotification
{
    public function __construct(public readonly Carbon $purgeAt)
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
            ->subject('Tu cuenta de Gesfar está bloqueada')
            ->line('La suscripción de tu farmacia no está activa y el acceso a Gesfar se ha bloqueado.')
            ->line('Si no la activas, todos los datos de tu cuenta se borrarán definitivamente el '.$this->purgeDate().'.')
            ->action('Activar suscripción', config('gesfar.app.front_url').'/suscripcion');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make('billing.account_blocked', 'Tu cuenta está bloqueada', 'Activa tu suscripción antes del '.$this->purgeDate().' para conservar tus datos.', '/suscripcion', null, null);
    }

    private function purgeDate(): string
    {
        return $this->purgeAt->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }
}
