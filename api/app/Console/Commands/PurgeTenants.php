<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Services\Purge\PurgeResult;
use App\Services\Purge\TenantPurger;
use Illuminate\Console\Command;
use Throwable;

class PurgeTenants extends Command
{
    protected $signature = 'gesfar:purge-tenants';

    protected $description = 'Borra definitivamente las cuentas caducadas cuyo plazo de borrado ha vencido';

    public function handle(TenantPurger $purger): int
    {
        $purged = 0;

        Tenant::query()
            ->where('billing_status', BillingStatus::Expired->value)
            ->whereNotNull('purge_scheduled_at')
            ->where('purge_scheduled_at', '<', now())
            ->eachById(function (Tenant $tenant) use ($purger, &$purged): void {
                try {
                    match ($purger->purge($tenant)) {
                        PurgeResult::Purged => $purged++,
                        PurgeResult::StateChanged => $this->warn("Cliente {$tenant->id} omitido (estado cambiado)."),
                        PurgeResult::LiveSubscription => $this->warn("Cliente {$tenant->id} omitido (suscripción viva en Stripe)."),
                    };
                } catch (Throwable $e) {
                    report($e);
                    $this->error("No se pudo borrar el cliente {$tenant->id}: {$e->getMessage()}");
                }
            });

        $this->info("{$purged} clientes borrados.");

        return self::SUCCESS;
    }
}
