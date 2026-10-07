<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Support\Billing\PlanQuantities;

final class BillingLifecycle
{
    public function __construct(private readonly BillingNotifier $notifier) {}

    public function transition(Tenant $tenant, BillingStatus $to): void
    {
        if ($to === BillingStatus::Expired) {
            $this->expire($tenant);

            return;
        }

        $tenant->forceFill([
            'billing_status' => $to,
            'billing_blocked_at' => null,
            'purge_scheduled_at' => null,
        ])->save();
    }

    public function expire(Tenant $tenant): void
    {
        if ($tenant->billing_status === BillingStatus::Expired) {
            return;
        }

        $tenant->forceFill([
            'billing_status' => BillingStatus::Expired,
            'billing_blocked_at' => now(),
            'purge_scheduled_at' => now()->addDays((int) config('gesfar.billing.purge_after_days')),
        ])->save();

        $this->notifier->notifyOwners(
            $tenant,
            'blocked',
            $tenant->billing_blocked_at->toDateString(),
            new AccountBlockedNotification($tenant->purge_scheduled_at),
        );
    }

    public function extendTrial(Tenant $tenant, int $days): void
    {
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
    }

    public function makeComplimentary(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'billing_status' => BillingStatus::Complimentary,
            'trial_ends_at' => null,
            'billing_blocked_at' => null,
            'purge_scheduled_at' => null,
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }

    public function restartTrial(Tenant $tenant): void
    {
        if ($tenant->billing_status !== BillingStatus::Complimentary) {
            throw ApiException::invalidTransition('Solo se puede reiniciar la prueba de una cuenta de cortesía.');
        }

        $tenant->forceFill([
            'billing_status' => BillingStatus::Trialing,
            'trial_ends_at' => now()->addDays((int) config('gesfar.billing.trial_days')),
        ])->save();
    }

    public function postponePurge(Tenant $tenant, int $days): void
    {
        if ($tenant->billing_status !== BillingStatus::Expired || $tenant->purge_scheduled_at === null) {
            throw ApiException::invalidTransition('Solo se puede posponer el borrado de una cuenta bloqueada.');
        }

        $tenant->forceFill(['purge_scheduled_at' => $tenant->purge_scheduled_at->copy()->addDays($days)])->save();
    }
}
