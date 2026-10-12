<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Jobs\Middleware\SetTenantContext;
use App\Models\User;
use App\Support\Notifications\NotificationPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use LogicException;

/**
 * Base de los avisos a los Titulares (hito 2; hito 6A, §3). Salen siempre por BillingNotifier::notifyOwners, que
 * deduplica en tenant_notices y fija el cliente: el canal database lo necesita también en el worker (webhooks y
 * comandos no tienen cliente en el contexto).
 */
abstract class BillingNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public ?int $tenantId = null;

    /**
     * Todos los avisos de facturación salen después del commit: si la transacción del webhook o del comando se deshace,
     * no se envía nada.
     */
    public function __construct()
    {
        $this->afterCommit();
    }

    public function forTenant(int $tenantId): static
    {
        $this->tenantId = $tenantId;

        return $this;
    }

    /**
     * @return list<object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        if ($this->tenantId === null) {
            throw new LogicException('Aviso de facturación sin cliente: envíalo con BillingNotifier::notifyOwners.');
        }

        return [new SetTenantContext($this->tenantId)];
    }

    /**
     * Campana siempre; email según la preferencia «billing» de quien lo recibe.
     *
     * @return list<string>
     */
    protected function bellAndMail(object $notifiable): array
    {
        $mail = ! $notifiable instanceof User || NotificationPreferences::wantsMail($notifiable, NotificationPreferences::BILLING);

        return $mail ? ['database', 'mail'] : ['database'];
    }
}
