<?php

declare(strict_types=1);

namespace App\Notifications\Centers;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso a quien creó la invitación: el centro ha enviado su ficha y queda pendiente de revisión.
 */
class CenterInvitationCompletedMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $centerId,
        public readonly string $centerName,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @return list<object>
     */
    public function middleware(User $notifiable, string $channel): array
    {
        return $notifiable->tenant_id !== null ? [new SetTenantContext($notifiable->tenant_id)] : [];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->centerName} ha completado su ficha")
            ->greeting('Hola, '.$notifiable->name)
            ->line("El centro {$this->centerName} ha rellenado su ficha con la invitación que enviaste.")
            ->line('Queda en estado «Pendiente» hasta que la revises y la actives.')
            ->action('Ver el centro', config('gesfar.app.front_url').'/centros/'.$this->centerId);
    }
}
