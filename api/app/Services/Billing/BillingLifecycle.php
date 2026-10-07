<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;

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
}
