<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

function actingOwner(array $tenantAttributes = []): Tenant
{
    $tenant = makeTenant($tenantAttributes);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    return $tenant;
}

it('crea un Checkout con el plan y mantiene la prueba restante', function () {
    config(['gesfar.app.front_url' => 'https://app.gesfar.es']);
    $tenant = actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(10)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 2, 'centers' => 1, 'users' => 4])->assertOk()
        ->assertJsonPath('data.url', 'https://checkout.stripe.test/session/'.$tenant->id);

    $checkout = billing()->checkouts[0];
    expect($checkout['plan'])->toBe(['pharmacies' => 2, 'centers' => 1, 'users' => 4])
        ->and($checkout['trial_end'])->toBe($tenant->trial_ends_at->toIso8601String())
        ->and($checkout['success'])->toBe('https://app.gesfar.es/suscripcion?checkout=success')
        ->and($checkout['cancel'])->toBe('https://app.gesfar.es/suscripcion?checkout=cancel');
});

it('si quedan menos de 48 horas de prueba el Checkout cobra ya', function () {
    actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addHours(47)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();

    expect(billing()->checkouts[0]['trial_end'])->toBeNull();
});

it('una cuenta caducada puede volver a activar sin prueba', function () {
    actingOwner(['billing_status' => 'expired', 'trial_ends_at' => now()->subDays(3)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();

    expect(billing()->checkouts[0]['trial_end'])->toBeNull();
});

it('no permite Checkout en cortesía ni con una suscripción ya activa', function () {
    actingOwner(['billing_status' => 'complimentary']);
    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_9', 'stripe_status' => 'active']);
    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('no permite un Checkout por debajo del uso actual', function () {
    $tenant = actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
    expect(billing()->calls['checkout'])->toBe(0);
});

it('cambia el plan de una suscripción activa y actualiza los límites al momento', function () {
    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);

    $this->putJson('/api/billing/plan', ['pharmacies' => 3, 'centers' => 5, 'users' => 8])->assertOk()
        ->assertJsonPath('data.limits', ['pharmacies' => 3, 'centers' => 5, 'users' => 8]);

    expect($tenant->fresh()->max_centers)->toBe(5);
});

it('no permite reducir el plan por debajo del uso', function () {
    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    User::factory()->for($tenant)->count(3)->create();

    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 2])
        ->assertStatus(422)->assertJsonPath('code', 'PLAN_BELOW_USAGE');
    expect(billing()->calls['changePlan'])->toBe(0);
});

it('sin suscripción no se puede cambiar el plan ni abrir el portal', function () {
    actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(5)]);

    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson('/api/billing/portal')->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('abre el portal de Stripe cuando hay cliente', function () {
    $tenant = actingOwner();
    $tenant->forceFill(['stripe_id' => 'cus_1'])->save();

    $this->postJson('/api/billing/portal')->assertOk()->assertJsonPath('data.url', 'https://billing.stripe.test/portal/'.$tenant->id);
});

it('un usuario sin billing.manage no puede usar Checkout, plan ni portal', function () {
    $tenant = makeTenant();
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::PHARMACIST));

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus(403);
    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus(403);
    $this->postJson('/api/billing/portal')->assertStatus(403);
});

it('no permite Checkout si ya hay una suscripción en curso aunque no esté al corriente', function () {
    $tenant = actingOwner();
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_2', 'stripe_status' => 'past_due']);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    expect(billing()->calls['checkout'])->toBe(0);
});

it('permite reactivar con Checkout si la única suscripción está cancelada', function () {
    $tenant = actingOwner(['billing_status' => 'expired']);
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_3', 'stripe_status' => 'canceled', 'ends_at' => now()->subDay()]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();
    expect(billing()->calls['checkout'])->toBe(1);
});

it('caduca los Checkouts abiertos del cliente antes de crear uno nuevo', function () {
    $tenant = actingOwner(['billing_status' => 'trialing', 'trial_ends_at' => now()->addDays(10)]);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();
    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertOk();

    expect(billing()->expiredCheckoutsFor)->toBe([$tenant->id, $tenant->id])
        ->and(billing()->calls['checkout'])->toBe(2);
});
