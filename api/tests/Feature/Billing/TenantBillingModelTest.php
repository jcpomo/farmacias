<?php

declare(strict_types=1);

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Support\Permissions\BaseRole;

it('castea el estado de cobro y las fechas', function () {
    $tenant = Tenant::factory()->trialing()->create();

    expect($tenant->billing_status)->toBe(BillingStatus::Trialing)
        ->and($tenant->trial_ends_at)->not->toBeNull()
        ->and($tenant->max_pharmacies)->toBe(10);
});

it('decide el acceso según el estado de cobro', function (string $state, bool $allowed) {
    $tenant = Tenant::factory()->{$state}()->create();

    expect($tenant->billingAllowsAccess())->toBe($allowed);
})->with([
    ['trialing', true],
    ['pastDue', true],
    ['complimentary', true],
    ['expired', false],
]);

it('un cliente activo por defecto tiene acceso', function () {
    expect(Tenant::factory()->create()->billingAllowsAccess())->toBeTrue();
});

it('usa el email de facturación o el de contacto para Stripe', function () {
    $tenant = Tenant::factory()->create(['contact_email' => 'contacto@f.es']);
    expect($tenant->stripeEmail())->toBe('contacto@f.es');

    $tenant->forceFill(['billing_email' => 'facturas@f.es'])->save();
    expect($tenant->stripeEmail())->toBe('facturas@f.es');
});

it('aplica el tipo de IVA configurado', function () {
    expect(Tenant::factory()->create()->taxRates())->toBe(['txr_iva21']);
});

it('solo el Titular tiene billing.manage', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST);

    inTenant($tenant, function () use ($owner, $pharmacist) {
        expect($owner->hasPermissionTo('billing.manage'))->toBeTrue()
            ->and($pharmacist->hasPermissionTo('billing.manage'))->toBeFalse();
    });
});
