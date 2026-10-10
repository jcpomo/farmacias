<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Tenant;
use App\Notifications\Billing\BillingNotification;
use App\Support\Billing\TenantOwners;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Throwable;

final class BillingNotifier
{
    /**
     * Envía el aviso a los Titulares una sola vez por (cliente, tipo, referencia): la campana se suma a esta misma
     * deduplicación. Fija el cliente del aviso (SetTenantContext en el worker). Devuelve si se envió.
     */
    public function notifyOwners(Tenant $tenant, string $type, string $reference, BillingNotification $notification): bool
    {
        $inserted = DB::table('tenant_notices')->insertOrIgnore([
            'tenant_id' => $tenant->id,
            'type' => $type,
            'reference' => $reference,
            'sent_at' => now(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        try {
            NotificationFacade::send(TenantOwners::of($tenant), $notification->forTenant($tenant->id));
        } catch (Throwable $e) {
            DB::table('tenant_notices')->where(['tenant_id' => $tenant->id, 'type' => $type, 'reference' => $reference])->delete();

            throw $e;
        }

        return true;
    }
}
