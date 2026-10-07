<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Services\Billing\BillingLifecycle;
use Illuminate\Console\Command;
use Throwable;

class ExpireTrials extends Command
{
    protected $signature = 'gesfar:expire-trials';

    protected $description = 'Bloquea las cuentas cuya prueba ha terminado sin suscripción';

    public function handle(BillingLifecycle $lifecycle): int
    {
        $count = 0;
        $failed = 0;

        Tenant::query()
            ->where('billing_status', BillingStatus::Trialing->value)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<', now())
            ->eachById(function (Tenant $tenant) use ($lifecycle, &$count, &$failed): void {
                try {
                    $lifecycle->expire($tenant);
                    $count++;
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $this->error("Error al caducar el cliente {$tenant->id}: {$e->getMessage()}");
                }
            });

        $this->info("{$count} pruebas caducadas.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
