<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Services\Billing\BillingLifecycle;
use Illuminate\Console\Command;

class ExpireTrials extends Command
{
    protected $signature = 'gesfar:expire-trials';

    protected $description = 'Bloquea las cuentas cuya prueba ha terminado sin suscripción';

    public function handle(BillingLifecycle $lifecycle): int
    {
        $count = 0;

        Tenant::query()
            ->where('billing_status', BillingStatus::Trialing->value)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<', now())
            ->each(function (Tenant $tenant) use ($lifecycle, &$count): void {
                $lifecycle->expire($tenant);
                $count++;
            });

        $this->info("{$count} pruebas caducadas.");

        return self::SUCCESS;
    }
}
