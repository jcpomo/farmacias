<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\Incident;
use App\Models\User;
use App\Support\Notifications\BellData;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base de los avisos de incidencias (hito 6B, §5): campana siempre y email (grupo «incidents») en los que lo llevan.
 * En cola, cifrados, después del commit y dentro del cliente. Los crea únicamente IncidentNotifier.
 */
abstract class IncidentNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * @param  array{id: int, name: string}  $actor
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly IncidentSnapshot $incident,
        public readonly array $actor,
    ) {
        $this->afterCommit();
    }

    abstract public function kind(): string;

    abstract public function title(): string;

    abstract public function body(): string;

    /**
     * Si el aviso sale también por email (según la preferencia «incidents» de quien lo recibe).
     */
    abstract protected function sendsMail(): bool;

    /**
     * El aviso lleva una copia de los datos (no el modelo): si la incidencia se borró mientras esperaba en la cola, no se
     * guarda ni se envía nada (la campana llevaría a un 404). Se evalúa en el worker, dentro del cliente.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Incident::query()->whereKey($this->incident->id)->exists();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $mail = $this->sendsMail()
            && $notifiable instanceof User
            && NotificationPreferences::wantsMail($notifiable, NotificationPreferences::INCIDENTS);

        return $mail ? ['database', 'mail'] : ['database'];
    }

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new SetTenantContext($this->tenantId)];
    }

    /**
     * Ruta interna de la web (campana).
     */
    public function path(): string
    {
        return '/incidencias/'.$this->incident->id;
    }

    /**
     * URL completa (botón del email).
     */
    public function url(): string
    {
        return (string) config('gesfar.app.front_url').$this->path();
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return BellData::make($this->kind(), $this->title(), $this->body(), $this->path(), $this->actor, ['type' => 'incident', 'id' => $this->incident->id]);
    }

    /**
     * El mismo texto que la campana y un botón a la incidencia.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->title()}: {$this->incident->code}")
            ->greeting('Hola')
            ->line($this->body())
            ->action('Ver incidencia', $this->url());
    }

    protected function actorName(): string
    {
        return $this->actor['name'];
    }
}
