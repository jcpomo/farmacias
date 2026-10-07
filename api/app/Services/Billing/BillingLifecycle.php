<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanQuantities;
use Illuminate\Support\Facades\DB;

/**
 * Cambios de estado de cobro. Cada cambio bloquea la fila del cliente, recarga su estado actual y revalida
 * las condiciones sobre él: un webhook o una acción de plataforma concurrentes pueden haberlo cambiado
 * desde que se cargó el modelo en memoria (p. ej. un pago de última hora mientras corre gesfar:expire-trials).
 */
final class BillingLifecycle
{
    public function __construct(private readonly BillingNotifier $notifier) {}

    public function transition(Tenant $tenant, BillingStatus $to): void
    {
        if ($to === BillingStatus::Expired) {
            $this->expire($tenant);

            return;
        }

        $this->locked($tenant, function (Tenant $tenant) use ($to): void {
            // Igual que en la sincronización: una cuenta de cortesía no la mueven los cambios de Stripe.
            if ($tenant->billing_status === BillingStatus::Complimentary) {
                return;
            }

            $attributes = [
                'billing_status' => $to,
                'billing_blocked_at' => null,
                'purge_scheduled_at' => null,
            ];
            if (in_array($to, [BillingStatus::Active, BillingStatus::PastDue], true)) {
                $attributes['trial_ends_at'] = null;
            }

            $tenant->forceFill($attributes)->save();
        });
    }

    /**
     * Bloquea la cuenta solo si la fila sigue como la vio quien llama (mismo estado y, en prueba, misma
     * fecha de fin). Si cambió entretanto (pagó, se amplió la prueba...), no hace nada ni envía el aviso.
     */
    public function expire(Tenant $tenant): void
    {
        $expectedStatus = $tenant->billing_status;
        $expectedTrialEnd = $tenant->trial_ends_at?->toIso8601String();

        if ($expectedStatus === BillingStatus::Expired) {
            return;
        }

        $changed = $this->locked($tenant, function (Tenant $tenant) use ($expectedStatus, $expectedTrialEnd): bool {
            if ($tenant->billing_status !== $expectedStatus || $tenant->trial_ends_at?->toIso8601String() !== $expectedTrialEnd) {
                return false;
            }

            $tenant->forceFill([
                'billing_status' => BillingStatus::Expired,
                'billing_blocked_at' => now(),
                'purge_scheduled_at' => now()->addDays((int) config('gesfar.billing.purge_after_days')),
            ])->save();

            return true;
        });

        if (! $changed || $tenant->billing_blocked_at === null) {
            return;
        }

        $this->notifier->notifyOwners(
            $tenant,
            'blocked',
            $tenant->billing_blocked_at->toDateString(),
            new AccountBlockedNotification($tenant->purge_scheduled_at),
        );
    }

    public function extendTrial(Tenant $tenant, int $days): void
    {
        $this->locked($tenant, function (Tenant $tenant) use ($days): void {
            if (! in_array($tenant->billing_status, [BillingStatus::Trialing, BillingStatus::Expired], true)) {
                throw ApiException::invalidTransition('Solo se puede ampliar la prueba de una cuenta en prueba o bloqueada.');
            }

            $from = $tenant->trial_ends_at !== null && $tenant->trial_ends_at->isFuture() ? $tenant->trial_ends_at : now();

            $tenant->forceFill([
                'billing_status' => BillingStatus::Trialing,
                'trial_ends_at' => $from->copy()->addDays($days),
                'billing_blocked_at' => null,
                'purge_scheduled_at' => null,
            ])->save();
        });
    }

    public function makeComplimentary(Tenant $tenant, PlanQuantities $plan): void
    {
        $this->locked($tenant, function (Tenant $tenant) use ($plan): void {
            if ($tenant->hasLiveSubscription()) {
                throw new ApiException(ErrorCode::ResourceInUse, 'El cliente tiene una suscripción activa en Stripe. Cancélala en Stripe antes de pasarlo a cortesía.', 409);
            }

            $tenant->forceFill([
                'billing_status' => BillingStatus::Complimentary,
                'trial_ends_at' => null,
                'billing_blocked_at' => null,
                'purge_scheduled_at' => null,
                'max_pharmacies' => $plan->pharmacies,
                'max_centers' => $plan->centers,
                'max_users' => $plan->users,
            ])->save();
        });
    }

    public function restartTrial(Tenant $tenant): void
    {
        $this->locked($tenant, function (Tenant $tenant): void {
            if ($tenant->billing_status !== BillingStatus::Complimentary) {
                throw ApiException::invalidTransition('Solo se puede reiniciar la prueba de una cuenta de cortesía.');
            }

            $tenant->forceFill([
                'billing_status' => BillingStatus::Trialing,
                'trial_ends_at' => now()->addDays((int) config('gesfar.billing.trial_days')),
            ])->save();
        });
    }

    public function postponePurge(Tenant $tenant, int $days): void
    {
        $this->locked($tenant, function (Tenant $tenant) use ($days): void {
            if ($tenant->billing_status !== BillingStatus::Expired || $tenant->purge_scheduled_at === null) {
                throw ApiException::invalidTransition('Solo se puede posponer el borrado de una cuenta bloqueada.');
            }

            $tenant->forceFill(['purge_scheduled_at' => $tenant->purge_scheduled_at->copy()->addDays($days)])->save();
        });
    }

    /**
     * Bloquea la fila del cliente, vuelca su estado actual en `$tenant` y ejecuta `$callback` en la misma transacción.
     *
     * @template TResult
     *
     * @param  callable(Tenant): TResult  $callback
     * @return TResult
     */
    private function locked(Tenant $tenant, callable $callback): mixed
    {
        return DB::transaction(function () use ($tenant, $callback): mixed {
            $row = Tenant::query()->whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $tenant->setRawAttributes($row->getAttributes(), true);

            return $callback($tenant);
        });
    }
}
