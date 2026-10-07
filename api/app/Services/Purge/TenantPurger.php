<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\BillingGateway;
use App\Contracts\TenantDataPurger;
use App\Models\PlatformEvent;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

final class TenantPurger
{
    /**
     * @param  iterable<TenantDataPurger>  $purgers
     */
    public function __construct(
        private readonly BillingGateway $gateway,
        private readonly TenantFilesPurger $files,
        private readonly iterable $purgers,
    ) {}

    public function purge(Tenant $tenant): void
    {
        // Primero Stripe: si falla, no se borra nada (no dejar una suscripción cobrando a una cuenta vacía).
        if ($tenant->stripe_id !== null) {
            $this->gateway->cancelSubscriptions($tenant);
        }

        $id = $tenant->id;

        DB::transaction(function () use ($tenant): void {
            foreach ($this->purgers as $purger) {
                $purger->purge($tenant);
            }
            $tenant->delete();
        });

        $this->files->purge($id);
        PlatformEvent::query()->create(['type' => 'tenant_purged', 'payload' => ['tenant_id' => $id]]);
    }
}
