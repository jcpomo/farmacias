<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\DemoRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DemoRequestReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly DemoRequest $demoRequest) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $d = $this->demoRequest;

        return (new MailMessage)
            ->subject("Nueva solicitud de demo: {$d->pharmacy_name}")
            ->line("Contacto: {$d->contact_name}")
            ->line("Email: {$d->email} · Teléfono: {$d->phone}")
            ->line('Provincia: '.($d->province ?? '—').' · Farmacias: '.($d->num_pharmacies ?? '—'))
            ->line('Mensaje: '.($d->message ?? '—'))
            ->action('Ver solicitudes', config('gesfar.app.front_url').'/platform/demo-requests');
    }
}
