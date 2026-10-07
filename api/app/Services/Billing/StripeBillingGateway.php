<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\BillingGateway;
use App\Exceptions\TenantHasLiveSubscription;
use App\Models\Tenant;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;
use Carbon\CarbonInterface;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;

/**
 * Implementación real con Cashier. No se ejecuta en la suite; se verifica a mano en modo test de Stripe.
 */
final class StripeBillingGateway implements BillingGateway
{
    public function prices(): PriceList
    {
        $stripe = Cashier::stripe();
        $amount = fn (string $resource): int => (int) $stripe->prices->retrieve($this->priceId($resource))->unit_amount;

        return new PriceList($amount('pharmacies'), $amount('centers'), $amount('users'), (string) config('gesfar.billing.currency'));
    }

    public function checkoutUrl(Tenant $tenant, PlanQuantities $plan, ?CarbonInterface $trialEnd, string $successUrl, string $cancelUrl): string
    {
        if (empty(config('gesfar.billing.tax_rate_id'))) {
            throw new \RuntimeException('STRIPE_TAX_RATE_ID no está configurado: no se puede crear el Checkout sin IVA.');
        }

        $items = [];
        foreach (PlanQuantities::RESOURCES as $resource) {
            if ($plan->get($resource) > 0) {
                $items[$this->priceId($resource)] = $plan->get($resource);
            }
        }

        $this->expireOpenCheckouts($tenant);

        $builder = $tenant->newSubscription('default', array_keys($items));
        foreach ($items as $price => $quantity) {
            $builder->quantity($quantity, $price);
        }
        if ($trialEnd !== null) {
            $builder->trialUntil($trialEnd);
        }

        $checkout = $builder->checkout([
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'locale' => 'es',
            'billing_address_collection' => 'required',
            'tax_id_collection' => ['enabled' => true],
            'customer_update' => ['name' => 'auto', 'address' => 'auto'],
        ]);

        return (string) $checkout->asStripeCheckoutSession()->url;
    }

    public function changePlan(Tenant $tenant, PlanQuantities $plan): PlanQuantities
    {
        /** @var Subscription $subscription */
        $subscription = $tenant->subscription('default');

        foreach (PlanQuantities::RESOURCES as $resource) {
            $price = $this->priceId($resource);
            $quantity = $plan->get($resource);

            if ($subscription->hasPrice($price)) {
                $subscription->updateQuantity($quantity, $price);
            } elseif ($quantity > 0) {
                $subscription->addPrice($price, $quantity);
            }
        }

        return $this->quantitiesOf($subscription->refresh());
    }

    public function portalUrl(Tenant $tenant, string $returnUrl): string
    {
        return $tenant->billingPortalUrl($returnUrl);
    }

    public function upcomingInvoice(Tenant $tenant): ?array
    {
        $invoice = $tenant->upcomingInvoice();

        return $invoice === null ? null : [
            'amount' => (int) $invoice->rawTotal(),
            'currency' => (string) config('gesfar.billing.currency'),
            'date' => $invoice->date()->toIso8601String(),
        ];
    }

    public function prepareForPurge(Tenant $tenant): void
    {
        if ($tenant->stripe_id === null) {
            return;
        }

        $this->expireOpenCheckouts($tenant);

        $stripe = Cashier::stripe();
        $subscriptions = [];
        foreach ($stripe->subscriptions->all(['customer' => $tenant->stripe_id, 'status' => 'all', 'limit' => 100])->autoPagingIterator() as $item) {
            $subscriptions[] = $item;
        }

        foreach ($subscriptions as $subscription) {
            if (in_array($subscription->status, ['active', 'trialing', 'past_due', 'incomplete'], true)) {
                throw new TenantHasLiveSubscription($tenant->id);
            }
        }

        foreach ($subscriptions as $subscription) {
            if (in_array($subscription->status, ['unpaid', 'paused'], true)) {
                $stripe->subscriptions->cancel($subscription->id, ['prorate' => false]);
            }
        }
    }

    /**
     * Caduca las sesiones de Checkout abiertas del cliente. Si una se acaba de pagar, Stripe rechaza la
     * caducidad y la excepción aborta la operación (la suscripción llegará por webhook).
     */
    private function expireOpenCheckouts(Tenant $tenant): void
    {
        if ($tenant->stripe_id === null) {
            return;
        }

        $sessions = Cashier::stripe()->checkout->sessions;
        $open = [];
        foreach ($sessions->all(['customer' => $tenant->stripe_id, 'status' => 'open', 'limit' => 100])->autoPagingIterator() as $session) {
            $open[] = $session->id;
        }

        foreach ($open as $id) {
            $sessions->expire($id);
        }
    }

    private function priceId(string $resource): string
    {
        return (string) config("gesfar.billing.prices.{$resource}");
    }

    private function quantitiesOf(Subscription $subscription): PlanQuantities
    {
        $byPrice = $subscription->items->pluck('quantity', 'stripe_price');
        $quantity = fn (string $resource): int => (int) ($byPrice[$this->priceId($resource)] ?? 0);

        return new PlanQuantities($quantity('pharmacies'), $quantity('centers'), $quantity('users'));
    }
}
