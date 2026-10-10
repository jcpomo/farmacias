<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Support\Notifications\BellData;
use Illuminate\Notifications\Messages\MailMessage;

class PaymentFailedNotification extends BillingNotification
{
    public function __construct()
    {
        $this->afterCommit();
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
            ->subject('No hemos podido cobrar tu suscripción de Gesfar')
            ->line('Stripe reintentará el cobro en los próximos días. Revisa o actualiza tu método de pago para no perder el acceso.')
            ->action('Revisar método de pago', config('gesfar.app.front_url').'/suscripcion');
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make('billing.payment_failed', 'No hemos podido cobrar tu suscripción', 'Revisa o actualiza tu método de pago para no perder el acceso.', '/suscripcion', null, null);
    }
}
