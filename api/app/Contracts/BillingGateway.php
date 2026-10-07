<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Exceptions\TenantHasLiveSubscription;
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

    /**
     * Antes de crear la sesión caduca los Checkouts abiertos del cliente: solo puede haber uno pagable a la vez
     * (dos pestañas o volver atrás no deben acabar en dos suscripciones).
     */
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

    /**
     * Caduca los Checkouts abiertos del cliente (para que no se pague una sesión de una cuenta ya borrada) y
     * consulta sus suscripciones en Stripe (fuente de verdad). Si alguna está viva lanza
     * TenantHasLiveSubscription; cancela las impagadas/pausadas. Sin stripe_id no hace nada.
     *
     * @throws TenantHasLiveSubscription
     */
    public function prepareForPurge(Tenant $tenant): void;
}
