<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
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
            ->subject('No hemos podido cobrar tu suscripción de Gesfar')
            ->line('Stripe reintentará el cobro en los próximos días. Revisa o actualiza tu método de pago para no perder el acceso.')
            ->action('Revisar método de pago', config('gesfar.app.front_url').'/suscripcion');
    }
}
