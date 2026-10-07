<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\BillingGateway;
use App\Models\Tenant;
use App\Support\Billing\PlanUsage;
use Throwable;

final class BillingSummary
{
    public function __construct(
        private readonly PlanUsage $usage,
        private readonly BillingGateway $gateway,
        private readonly BillingActions $actions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Tenant $tenant): array
    {
        $hasSubscription = $tenant->hasActiveSubscription();

        return [
            'status' => $tenant->billing_status->value,
            'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
            'billing_blocked_at' => $tenant->billing_blocked_at?->toIso8601String(),
            'purge_scheduled_at' => $tenant->purge_scheduled_at?->toIso8601String(),
            'limits' => $tenant->limits()->toArray(),
            'usage' => $this->usage->for($tenant)->toArray(),
            'has_subscription' => $hasSubscription,
            'can_checkout' => $this->actions->checkoutBlocker($tenant) === null,
            'can_change_plan' => $this->actions->planChangeBlocker($tenant) === null,
            'card' => $tenant->pm_last_four !== null ? ['brand' => $tenant->pm_type, 'last4' => $tenant->pm_last_four] : null,
            'upcoming_invoice' => $hasSubscription ? $this->upcoming($tenant) : null,
        ];
    }

    /**
     * @return array{amount: int, currency: string, date: string}|null
     */
    private function upcoming(Tenant $tenant): ?array
    {
        try {
            return $this->gateway->upcomingInvoice($tenant);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
