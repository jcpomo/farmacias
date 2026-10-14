<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

/**
 * @param  array<string, int>  $quantities  ['pharmacies' => 2, ...]
 * @return array<string, mixed>
 */
function stripeSubscription(string $customer, string $status, array $quantities, string $id = 'sub_test'): array
{
    $items = [];
    foreach ($quantities as $resource => $quantity) {
        $price = (string) config("gesfar.billing.prices.{$resource}");
        $items[] = ['id' => "si_{$id}_{$resource}", 'price' => ['id' => $price, 'product' => 'prod_gesfar'], 'quantity' => $quantity];
    }

    return [
        'id' => $id,
        'object' => 'subscription',
        'customer' => $customer,
        'status' => $status,
        'items' => ['object' => 'list', 'data' => $items],
        'metadata' => ['type' => 'default', 'name' => 'default'],
        'trial_end' => null,
        'cancel_at_period_end' => false,
        'current_period_end' => now()->addMonth()->timestamp,
        'quantity' => null,
    ];
}

/**
 * @param  array<string, mixed>  $object
 */
function postStripeEvent(string $type, array $object, string $eventId = 'evt_1', ?string $secret = null, ?int $created = null): TestResponse
{
    // `created` del evento (Stripe lo envía siempre): por defecto el reloj real, que no mueve travelTo, para que los
    // eventos de una misma prueba sigan en orden.
    $payload = json_encode([
        'id' => $eventId,
        'object' => 'event',
        'type' => $type,
        'created' => $created ?? time(),
        'data' => ['object' => $object],
    ], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret ?? (string) config('cashier.webhook.secret'));

    return test()->call('POST', '/api/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], $payload);
}
