<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Models\StripeEvent;
use App\Models\Tenant;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Services\Billing\BillingNotifier;
use App\Services\Billing\TenantBillingSync;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Symfony\Component\HttpFoundation\Response;

class StripeWebhookController extends WebhookController
{
    public function handleWebhook(Request $request): Response
    {
        $payload = json_decode($request->getContent(), true);
        $eventId = is_array($payload) && is_string($payload['id'] ?? null) ? $payload['id'] : null;

        if ($eventId !== null && StripeEvent::query()->whereKey($eventId)->exists()) {
            return new Response('Webhook ya procesado', 200);
        }

        $response = parent::handleWebhook($request);

        if ($eventId !== null && $response->isSuccessful()) {
            StripeEvent::query()->insertOrIgnore(['id' => $eventId, 'type' => (string) ($payload['type'] ?? ''), 'processed_at' => now()]);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionCreated(array $payload): Response
    {
        $response = parent::handleCustomerSubscriptionCreated($payload);
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionUpdated(array $payload): Response
    {
        $response = parent::handleCustomerSubscriptionUpdated($payload);
        $this->sync($payload);

        return $response ?? $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionDeleted(array $payload): Response
    {
        $response = parent::handleCustomerSubscriptionDeleted($payload);
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleInvoicePaymentFailed(array $payload): Response
    {
        $invoice = $payload['data']['object'];
        $tenant = $this->tenantFor($invoice['customer'] ?? null);

        if ($tenant !== null) {
            app(BillingNotifier::class)->notifyOwners($tenant, 'payment_failed', (string) ($invoice['id'] ?? ''), new PaymentFailedNotification);
        }

        return $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sync(array $payload): void
    {
        $subscription = $payload['data']['object'];
        $tenant = $this->tenantFor($subscription['customer'] ?? null);

        if ($tenant === null) {
            return;
        }

        app(TenantContext::class)->runAs($tenant, fn () => app(TenantBillingSync::class)->fromStripeSubscription($tenant, $subscription));
    }

    private function tenantFor(mixed $customerId): ?Tenant
    {
        return is_string($customerId) ? Tenant::query()->where('stripe_id', $customerId)->first() : null;
    }
}
