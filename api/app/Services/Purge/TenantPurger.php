<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Contracts\BillingGateway;
use App\Contracts\TenantDataPurger;
use App\Enums\BillingStatus;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\PlatformEvent;
use App\Models\Tenant;
use App\Services\Export\TenantExporter;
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
        private readonly TenantExporter $exporter,
        private readonly iterable $purgers,
    ) {}

    /**
     * `$force` omite SOLO la comprobación de fecha de borrado; el estado Expired y Stripe se comprueban siempre.
     */
    public function purge(Tenant $tenant, bool $force = false): PurgeResult
    {
        $id = $tenant->id;

        // Hito 7, §4.4: copia cifrada antes de borrar, solo si de verdad toca borrar. Si falla, lanza y no se borra nada.
        if ((bool) config('gesfar.export.before_purge')) {
            $current = Tenant::query()->find($id);

            if ($current === null || ! self::isDue($current, $force)) {
                return PurgeResult::StateChanged;
            }

            $this->exporter->export($current);
        }

        try {
            $purged = DB::transaction(function () use ($id, $force): bool {
                // Orden global de bloqueo de facturación: primero las suscripciones del cliente y después su fila
                // (`tenants`), igual que el webhook de Stripe (TenantBillingSync bloquea la suscripción del evento y
                // luego el cliente). Al revés, un webhook y una purga simultáneos se bloquearían mutuamente.
                DB::table('subscriptions')->where('tenant_id', $id)->orderBy('id')->lockForUpdate()->pluck('id');

                // Se revalida con bloqueo: el cliente pudo pagar/reactivarse tras cargarlo el comando.
                $locked = Tenant::query()->lockForUpdate()->find($id);
                if ($locked === null || ! self::isDue($locked, $force)) {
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

    /**
     * Toca borrarlo: bloqueado (Expired) y con la fecha de borrado vencida; `$force` omite solo la fecha.
     */
    private static function isDue(Tenant $tenant, bool $force): bool
    {
        return $tenant->billing_status === BillingStatus::Expired
            && ($force || $tenant->purge_scheduled_at?->isPast() === true);
    }
}
