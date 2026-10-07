<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;
use Carbon\CarbonInterface;

/**
 * Única puerta a Stripe. En las pruebas se sustituye por Tests\Support\FakeBillingGateway.
 */
interface BillingGateway
{
    public function prices(): PriceList;

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string;

    /**
     * Cambia las cantidades de la suscripción y devuelve las que confirma Stripe.
     */
    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities;

    public function portalUrl(Tenant $tenant, string $returnUrl): string;

    /**
     * @return array{amount: int, currency: string, date: string}|null
     */
    public function upcomingInvoice(Tenant $tenant): ?array;

    public function cancelSubscriptions(Tenant $tenant): void;
}
