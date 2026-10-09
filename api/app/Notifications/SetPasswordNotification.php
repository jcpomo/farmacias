<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SetPasswordNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $token)
    {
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
     * La invitación de un usuario de cliente se ejecuta en la cola dentro de su cliente.
     *
     * @return list<object>
     */
    public function middleware(User $notifiable, string $channel): array
    {
        return $notifiable->tenant_id !== null ? [new SetTenantContext($notifiable->tenant_id)] : [];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = config('gesfar.app.front_url').'/set-password?'.http_build_query(['token' => $this->token, 'email' => $notifiable->email]);

        return (new MailMessage)
            ->subject('Bienvenido a Gesfar: crea tu contraseña')
            ->greeting('Hola, '.$notifiable->name)
            ->line('Se ha creado tu usuario en Gesfar. Para empezar, crea tu contraseña.')
            ->action('Crear contraseña', $url)
            ->line('El enlace caduca en 72 horas. Si caduca, usa "¿Has olvidado tu contraseña?" en la pantalla de acceso.');
    }
}
