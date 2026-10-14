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
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Http\Controllers\WebhookController;
use Laravel\Cashier\Subscription;
use Symfony\Component\HttpFoundation\Response;

class StripeWebhookController extends WebhookController
{
    public function handleWebhook(Request $request): Response
    {
        if (! config('cashier.webhook.secret') && ! app()->environment(['local', 'testing'])) {
            report(new \RuntimeException('STRIPE_WEBHOOK_SECRET no configurado: webhook rechazado.'));

            return new Response('Webhook no configurado', 500);
        }

        $payload = json_decode($request->getContent(), true);
        $eventId = is_array($payload) && is_string($payload['id'] ?? null) ? $payload['id'] : null;

        if ($eventId !== null && StripeEvent::query()->whereKey($eventId)->exists()) {
            return new Response('Webhook ya procesado', 200);
        }

        return DB::transaction(function () use ($request, $payload, $eventId): Response {
            $response = parent::handleWebhook($request);

            if ($eventId !== null && $response->isSuccessful()) {
                StripeEvent::query()->insertOrIgnore(['id' => $eventId, 'type' => (string) ($payload['type'] ?? ''), 'processed_at' => now()]);
            }

            return $response;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionCreated(array $payload): Response
    {
        $sync = app(TenantBillingSync::class);

        if ($sync->isStaleSubscriptionEvent($payload)) {
            return $this->successMethod();
        }

        $data = $payload['data']['object'];
        $tenant = $this->tenantFor($data['customer'] ?? null);
        $trialEndsAt = $tenant?->trial_ends_at;

        $response = parent::handleCustomerSubscriptionCreated($payload);
        $sync->rememberSubscriptionEvent($payload);

        // Cashier borra la prueba genérica al crear cualquier suscripción; un Checkout sin pagar no debe quitarla.
        if ($tenant !== null && $trialEndsAt !== null && ! in_array($data['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
            Tenant::query()->whereKey($tenant->id)->update(['trial_ends_at' => $trialEndsAt]);
        }
        $this->sync($payload);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionUpdated(array $payload): Response
    {
        $sync = app(TenantBillingSync::class);

        if ($sync->isStaleSubscriptionEvent($payload)) {
            return $this->successMethod();
        }

        $data = $payload['data']['object'];
        $tenant = $this->tenantFor($data['customer'] ?? null);
        $local = $tenant?->subscriptions()->where('stripe_id', $data['id'] ?? '')->first();

        if ($local instanceof Subscription && (in_array($local->stripe_status, ['canceled', 'incomplete_expired'], true) || $local->ended())) {
            return $this->successMethod();
        }

        $response = parent::handleCustomerSubscriptionUpdated($payload);
        $sync->rememberSubscriptionEvent($payload);
        $this->sync($payload);

        return $response ?? $this->successMethod();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function handleCustomerSubscriptionDeleted(array $payload): Response
    {
        $sync = app(TenantBillingSync::class);

        if ($sync->isStaleSubscriptionEvent($payload)) {
            return $this->successMethod();
        }

        $response = parent::handleCustomerSubscriptionDeleted($payload);
        $sync->rememberSubscriptionEvent($payload);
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
            // Se responde 200 igualmente, pero una suscripción viva sin cuenta (p. ej. un Checkout pagado tras
            // borrar el cliente) se está cobrando: hay que revisarla en Stripe.
            if (in_array($subscription['status'] ?? null, ['active', 'trialing', 'past_due'], true)) {
                report(new \RuntimeException(sprintf(
                    'Suscripción %s viva (%s) de un cliente de Stripe desconocido: %s',
                    (string) ($subscription['id'] ?? '?'),
                    (string) $subscription['status'],
                    is_string($subscription['customer'] ?? null) ? $subscription['customer'] : '?',
                )));
            }

            return;
        }

        app(TenantContext::class)->runAs($tenant, fn () => app(TenantBillingSync::class)->syncFromLocalSubscriptions($tenant));
    }

    private function tenantFor(mixed $customerId): ?Tenant
    {
        return is_string($customerId) ? Tenant::query()->where('stripe_id', $customerId)->first() : null;
    }
}
