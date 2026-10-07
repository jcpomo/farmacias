<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Notifications\Billing\AccountBlockedNotification;
use App\Notifications\Billing\PaymentFailedNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;

function customerTenant(array $attributes = []): Tenant
{
    $tenant = makeTenant($attributes + ['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);
    $tenant->forceFill(['stripe_id' => 'cus_A'])->save();
    makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'owner@a.es']);

    return $tenant;
}

beforeEach(fn () => Notification::fake());

it('una suscripción creada activa el cliente y fija los límites desde Stripe', function () {
    $tenant = customerTenant();

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 2, 'centers' => 3, 'users' => 6]))->assertOk();

    $tenant->refresh();
    expect($tenant->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->limits()->toArray())->toBe(['pharmacies' => 2, 'centers' => 3, 'users' => 6])
        ->and($tenant->subscriptions()->count())->toBe(1);
});

it('una suscripción en prueba de Stripe con tarjeta cuenta como activa', function () {
    $tenant = customerTenant();

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'trialing', ['pharmacies' => 1, 'users' => 2]))->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->max_centers)->toBe(0);
});

it('past_due pasa a impago con acceso y unpaid bloquea con fecha de borrado y aviso', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]), 'evt_0');

    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'past_due', ['pharmacies' => 1, 'users' => 1]), 'evt_1')->assertOk();
    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::PastDue);

    $this->travelTo(now()->startOfDay());
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'unpaid', ['pharmacies' => 1, 'users' => 1]), 'evt_2')->assertOk();
    $tenant->refresh();
    expect($tenant->billing_status)->toBe(BillingStatus::Expired)
        ->and($tenant->purge_scheduled_at->toDateString())->toBe(now()->addDays(30)->toDateString());
    Notification::assertSentTo($tenant->users()->first(), AccountBlockedNotification::class);
});

it('una suscripción cancelada bloquea la cuenta', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]), 'evt_0');

    postStripeEvent('customer.subscription.deleted', stripeSubscription('cus_A', 'canceled', ['pharmacies' => 1, 'users' => 1]), 'evt_1')->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Expired);
});

it('pagar estando bloqueado reactiva la cuenta y anula el borrado', function () {
    $tenant = customerTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(10), 'billing_blocked_at' => now()->subDays(20)]);

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]))->assertOk();

    $tenant->refresh();
    expect($tenant->billing_status)->toBe(BillingStatus::Active)
        ->and($tenant->purge_scheduled_at)->toBeNull()
        ->and($tenant->billing_blocked_at)->toBeNull();
});

it('un evento repetido se procesa una sola vez', function () {
    $tenant = customerTenant(['billing_status' => 'active']);
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1]), 'evt_0');
    $deleted = stripeSubscription('cus_A', 'canceled', ['pharmacies' => 1, 'users' => 1]);

    postStripeEvent('customer.subscription.deleted', $deleted, 'evt_dup')->assertOk();
    postStripeEvent('customer.subscription.deleted', $deleted, 'evt_dup')->assertOk();

    Notification::assertSentToTimes($tenant->users()->first(), AccountBlockedNotification::class, 1);
});

it('un cliente de Stripe desconocido responde 200 sin hacer nada', function () {
    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_desconocido', 'active', ['pharmacies' => 1, 'users' => 1]))->assertOk();

    expect(Tenant::query()->count())->toBe(0);
});

it('una cuenta de cortesía ignora los cambios de Stripe', function () {
    $tenant = customerTenant(['billing_status' => 'complimentary', 'max_pharmacies' => 9]);

    postStripeEvent('customer.subscription.updated', stripeSubscription('cus_A', 'unpaid', ['pharmacies' => 1, 'users' => 1]))->assertOk();

    expect($tenant->refresh()->billing_status)->toBe(BillingStatus::Complimentary)->and($tenant->max_pharmacies)->toBe(9);
});

it('un cobro fallido avisa al Titular', function () {
    $tenant = customerTenant(['billing_status' => 'active']);

    postStripeEvent('invoice.payment_failed', ['id' => 'in_1', 'object' => 'invoice', 'customer' => 'cus_A', 'amount_due' => 23668])->assertOk();

    Notification::assertSentTo($tenant->users()->first(), PaymentFailedNotification::class);
});

it('rechaza una firma incorrecta', function () {
    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', []), 'evt_x', 'whsec_falso')
        ->assertStatus(403);
});

it('avisa cuando un cliente acaba con varias suscripciones activas en Stripe', function () {
    Exceptions::fake();
    $tenant = customerTenant();

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1], 'sub_1'), 'evt_1')->assertOk();
    Exceptions::assertNothingReported();

    postStripeEvent('customer.subscription.created', stripeSubscription('cus_A', 'active', ['pharmacies' => 1, 'users' => 1], 'sub_2'), 'evt_2')->assertOk();

    expect($tenant->subscriptions()->count())->toBe(2);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === "Cliente {$tenant->id} con varias suscripciones activas en Stripe");
});
