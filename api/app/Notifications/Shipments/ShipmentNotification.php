<?php

declare(strict_types=1);

namespace App\Notifications\Shipments;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Notifications\BellData;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base de los avisos de albaranes (hito 6A, §3 y §4.3): campana siempre y email (grupo «shipments») solo en los que lo
 * llevan. En cola, cifrados, después del commit y dentro del cliente. Los crea únicamente ShipmentNotifier.
 */
abstract class ShipmentNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * @param  array{id: int, name: string}|null  $actor
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly ShipmentSnapshot $shipment,
        public readonly ?array $actor,
    ) {
        $this->afterCommit();
    }

    abstract public function kind(): string;

    abstract public function title(): string;

    /**
     * Si el aviso sale también por email (según la preferencia «shipments» de quien lo recibe).
     */
    abstract protected function sendsMail(): bool;

    public function body(): string
    {
        return $this->shipment->label();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $mail = $this->sendsMail()
            && $notifiable instanceof User
            && NotificationPreferences::wantsMail($notifiable, NotificationPreferences::SHIPMENTS);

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
        return '/albaranes/'.$this->shipment->id;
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
        return BellData::make($this->kind(), $this->title(), $this->body(), $this->path(), $this->actor, ['type' => 'shipment', 'id' => $this->shipment->id]);
    }

    /**
     * @param  list<string>  $lines
     */
    protected function mail(string $subject, array $lines): MailMessage
    {
        $message = (new MailMessage)->subject($subject)->greeting('Hola');

        foreach ($lines as $line) {
            $message->line($line);
        }

        return $message->action('Ver albarán', $this->url());
    }

    /**
     * @return list<string>
     */
    protected function centerLine(): array
    {
        return $this->shipment->centerName === '' ? [] : ["Centro: {$this->shipment->centerName}"];
    }
}
