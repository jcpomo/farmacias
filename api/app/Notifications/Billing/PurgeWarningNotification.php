<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;

/**
 * Aviso de borrado definitivo próximo. No está en el catálogo de la campana (hito 6A, §3): solo email y sin
 * preferencia, porque avisa de una pérdida de datos.
 */
class PurgeWarningNotification extends BillingNotification
{
    public function __construct(public readonly int $daysLeft, public readonly Carbon $purgeAt)
    {
        parent::__construct();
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
