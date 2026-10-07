<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\BillingGateway;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;
use Carbon\CarbonInterface;
use RuntimeException;

// No es final: algunas pruebas la extienden para simular fallos de Stripe.
class FakeBillingGateway implements BillingGateway
{
    public PriceList $prices;

    public bool $failPrices = false;

    /** @var array<string, int> */
    public array $calls = ['prices' => 0, 'checkout' => 0, 'changePlan' => 0, 'portal' => 0];

    /** @var list<array{tenant_id: int, plan: array<string, int>, trial_end: ?string, success: string, cancel: string}> */
    public array $checkouts = [];

    public int $liveSubscriptionsInStripe = 0;

    /** @var list<int> */
    public array $preparedTenants = [];

    /**
     * Clientes cuyos Checkouts abiertos se caducaron (al crear un Checkout nuevo y al preparar el borrado).
     *
     * @var list<int>
     */
    public array $expiredCheckoutsFor = [];

    /** @var array{amount: int, currency: string, date: string}|null */
    public ?array $upcoming = null;

    public function __construct()
    {
        $this->prices = new PriceList(4900, 2900, 990, 'eur');
    }

    public function prices(): PriceList
    {
        $this->calls['prices']++;

        if ($this->failPrices) {
            throw new RuntimeException('Stripe no disponible');
        }

        return $this->prices;
    }

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string
    {
        $this->calls['checkout']++;
        $this->expiredCheckoutsFor[] = $tenant->id;
        $this->checkouts[] = [
            'tenant_id' => $tenant->id,
            'plan' => $plan->toArray(),
            'trial_end' => $trialEnd?->toIso8601String(),
            'success' => $successUrl,
            'cancel' => $cancelUrl,
        ];

        return 'https://checkout.stripe.test/session/'.$tenant->id;
    }

    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities
    {
        $this->calls['changePlan']++;

        return $plan;
    }

    public function portalUrl(Tenant $tenant, string $returnUrl): string
    {
        $this->calls['portal']++;

        return 'https://billing.stripe.test/portal/'.$tenant->id;
    }

    public function upcomingInvoice(Tenant $tenant): ?array
    {
        return $this->upcoming;
    }

    public function prepareForPurge(Tenant $tenant): void
    {
        $this->expiredCheckoutsFor[] = $tenant->id;
        if ($this->liveSubscriptionsInStripe > 0) {
            throw new TenantHasLiveSubscription($tenant->id);
        }
        $this->preparedTenants[] = $tenant->id;
    }
}
