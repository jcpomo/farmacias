<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use Laravel\Cashier\Subscription;

final class TenantBillingSync
{
    public function __construct(private readonly BillingLifecycle $lifecycle) {}

    /**
     * @param  array<string, mixed>  $subscription  objeto `subscription` del webhook de Stripe
     */
    public function fromStripeSubscription(Tenant $tenant, array $subscription): void
    {
        if ($tenant->billing_status === BillingStatus::Complimentary) {
            return;
        }

        $this->applyLimits($tenant, $this->quantitiesFrom($subscription));

        $status = match ($subscription['status'] ?? null) {
            'active', 'trialing' => BillingStatus::Active,
            'past_due' => BillingStatus::PastDue,
            'unpaid', 'canceled', 'incomplete_expired' => BillingStatus::Expired,
            default => null,
        };

        if ($status !== null) {
            $this->lifecycle->transition($tenant, $status);
        }

        $this->reportDuplicateSubscriptions($tenant);
    }

    public function applyLimits(Tenant $tenant, PlanQuantities $plan): void
    {
        $tenant->forceFill([
            'max_pharmacies' => $plan->pharmacies,
            'max_centers' => $plan->centers,
            'max_users' => $plan->users,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    public function quantitiesFrom(array $subscription): PlanQuantities
    {
        $byPrice = [];
        foreach ($subscription['items']['data'] ?? [] as $item) {
            $byPrice[$item['price']['id'] ?? ''] = (int) ($item['quantity'] ?? 0);
        }

        $quantity = fn (string $resource): int => $byPrice[(string) config("gesfar.billing.prices.{$resource}")] ?? 0;

        return new PlanQuantities($quantity('pharmacies'), $quantity('centers'), $quantity('users'));
    }

    /**
     * Dos Checkouts en paralelo pueden dejar al cliente con varias suscripciones vivas: se avisa para revisarlo.
     */
    private function reportDuplicateSubscriptions(Tenant $tenant): void
    {
        $live = $tenant->subscriptions()
            ->whereNotIn('stripe_status', ['canceled', 'incomplete_expired'])
            ->get()
            ->filter(fn ($subscription): bool => $subscription instanceof Subscription && ! $subscription->ended())
            ->count();

        if ($live > 1) {
            report(new \RuntimeException("Cliente {$tenant->id} con varias suscripciones activas en Stripe"));
        }
    }
}
