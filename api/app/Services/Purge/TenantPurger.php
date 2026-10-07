<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\BillingGateway;
use App\Contracts\TenantDataPurger;
use App\Enums\BillingStatus;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\PlatformEvent;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Throwable;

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

    /**
     * `$force` omite SOLO la comprobación de fecha de borrado; el estado Expired y Stripe se comprueban siempre.
     */
    public function purge(Tenant $tenant, bool $force = false): PurgeResult
    {
        $id = $tenant->id;

        try {
            $purged = DB::transaction(function () use ($id, $force): bool {
                // Se revalida con bloqueo: el cliente pudo pagar/reactivarse tras cargarlo el comando.
                $locked = Tenant::query()->lockForUpdate()->find($id);
                if ($locked === null
                    || $locked->billing_status !== BillingStatus::Expired
                    || (! $force && $locked->purge_scheduled_at?->isPast() !== true)) {
                    return false;
                }

                // Stripe es la fuente de verdad: si falla o hay suscripción viva, se aborta y no se borra nada.
                if ($locked->stripe_id !== null) {
                    $this->gateway->prepareForPurge($locked);
                }

                foreach ($this->purgers as $purger) {
                    $purger->purge($locked);
                }
                $locked->delete();
                PlatformEvent::query()->create(['type' => 'tenant_purged', 'payload' => ['tenant_id' => $id]]);

                return true;
            });
        } catch (TenantHasLiveSubscription $e) {
            report($e);

            return PurgeResult::LiveSubscription;
        }

        if (! $purged) {
            return PurgeResult::StateChanged;
        }

        try {
            $this->files->purge($id);
        } catch (Throwable $e) {
            report($e);
        }

        return PurgeResult::Purged;
    }
}
