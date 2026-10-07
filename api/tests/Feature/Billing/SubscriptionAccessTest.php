<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Support\Permissions\BaseRole;
use Laravel\Sanctum\Sanctum;

it('una cuenta caducada puede iniciar sesión y ve su estado de cobro', function () {
    $tenant = makeTenant(['billing_status' => 'expired', 'purge_scheduled_at' => now()->addDays(20)]);
    makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'ana@f.es', 'password' => 'Clave1234']);

    $this->postJson('/api/auth/login', ['email' => 'ana@f.es', 'password' => 'Clave1234'])->assertOk()
        ->assertJsonPath('data.billing.status', 'expired')
        ->assertJsonPath('data.billing.limits', ['pharmacies' => 10, 'centers' => 10, 'users' => 20])
        ->assertJsonStructure(['data' => ['billing' => ['status', 'trial_ends_at', 'purge_scheduled_at', 'limits']]]);
});

it('una cuenta caducada recibe 402 en las rutas de cliente, pero el Titular entra en facturación', function () {
    $tenant = makeTenant(['billing_status' => 'expired']);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/account')->assertStatus(402)
        ->assertExactJson(['message' => 'La suscripción de tu farmacia no está activa. El titular puede activarla en Mi suscripción.', 'code' => 'SUBSCRIPTION_REQUIRED']);
    $this->getJson('/api/billing')->assertOk()->assertJsonPath('data.status', 'expired');
});

it('un usuario que no es Titular no puede ver la facturación', function () {
    $tenant = makeTenant(['billing_status' => 'expired']);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::PHARMACIST));

    $this->getJson('/api/billing')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    $this->getJson('/api/account')->assertStatus(402);
});

it('prueba, impago con reintentos y cortesía tienen acceso normal', function (string $status) {
    $tenant = makeTenant(['billing_status' => $status]);
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/account')->assertOk();
})->with(['trialing', 'past_due', 'complimentary', 'active']);

it('el resumen de facturación incluye límites, uso, tarjeta y próxima factura', function () {
    $tenant = makeTenant(['max_pharmacies' => 3]);
    $tenant->forceFill(['stripe_id' => 'cus_1', 'pm_type' => 'visa', 'pm_last_four' => '4242'])->save();
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']);
    billing()->upcoming = ['amount' => 23668, 'currency' => 'eur', 'date' => '2026-11-07T00:00:00+00:00'];
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/billing')->assertOk()
        ->assertJsonPath('data.limits.pharmacies', 3)
        ->assertJsonPath('data.usage.pharmacies', 2)
        ->assertJsonPath('data.usage.users', 1)
        ->assertJsonPath('data.has_subscription', true)
        ->assertJsonPath('data.card', ['brand' => 'visa', 'last4' => '4242'])
        ->assertJsonPath('data.upcoming_invoice.amount', 23668);
});

it('un Titular solo ve la facturación de su propio cliente', function () {
    $b = makeTenant(['max_pharmacies' => 9]);
    $a = makeTenant(['max_pharmacies' => 2]);
    Sanctum::actingAs(makeTenantUser($a, role: BaseRole::OWNER));

    $this->getJson('/api/billing')->assertOk()->assertJsonPath('data.limits.pharmacies', 2);
});

it('el resumen indica si se puede activar o cambiar el plan según el estado', function (string $status, ?string $subscription, bool $canCheckout, bool $canChangePlan) {
    $tenant = makeTenant(['billing_status' => $status, 'trial_ends_at' => $status === 'trialing' ? now()->addDays(5) : null]);
    if ($subscription !== null) {
        $tenant->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => $subscription]);
    }
    Sanctum::actingAs(makeTenantUser($tenant, role: BaseRole::OWNER));

    $this->getJson('/api/billing')->assertOk()
        ->assertJsonPath('data.can_checkout', $canCheckout)
        ->assertJsonPath('data.can_change_plan', $canChangePlan);

    $this->postJson('/api/billing/checkout', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus($canCheckout ? 200 : 422);
    $this->putJson('/api/billing/plan', ['pharmacies' => 1, 'centers' => 0, 'users' => 1])->assertStatus($canChangePlan ? 200 : 422);
})->with([
    'en prueba' => ['trialing', null, true, false],
    'activa' => ['active', 'active', false, true],
    'impago' => ['past_due', 'past_due', false, false],
    'caducada' => ['expired', null, true, false],
    'caducada con suscripción unpaid' => ['expired', 'unpaid', false, false],
    'cortesía' => ['complimentary', null, false, false],
]);
