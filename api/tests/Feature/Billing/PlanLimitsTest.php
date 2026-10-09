<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\User;
use App\Support\Billing\PlanLimits;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PlanUsage;
use App\Support\Permissions\BaseRole;

it('cuenta farmacias, usuarios activos y centros activos no eliminados del cliente', function () {
    $tenant = makeTenant();
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant)->delete();
    makeTenantUser($tenant, attributes: ['active' => false]);
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());
    makeCenter($tenant);
    makeCenter($tenant, attributes: ['status' => 'pending']);
    makeCenter($tenant, attributes: ['status' => 'inactive']);
    $deleted = makeCenter($tenant);
    inTenant($tenant, fn () => $deleted->delete());
    $other = makeTenant();
    makeTenantUser($other);
    inTenant($other, fn () => Pharmacy::factory()->create());
    makeCenter($other);

    expect(app(PlanUsage::class)->for($tenant)->toArray())->toBe(['pharmacies' => 2, 'centers' => 1, 'users' => 1]);
});

it('permite añadir mientras quede margen y bloquea al llegar al límite', function () {
    $tenant = makeTenant(['max_pharmacies' => 2]);
    inTenant($tenant, fn () => Pharmacy::factory()->create());
    $limits = app(PlanLimits::class);

    $limits->assertCanAdd($tenant, 'pharmacies');
    inTenant($tenant, fn () => Pharmacy::factory()->create());

    expect(fn () => $limits->assertCanAdd($tenant, 'pharmacies'))
        ->toThrow(fn (ApiException $e) => expect($e->errorCode->value)->toBe('PLAN_LIMIT_REACHED')
            ->and($e->status)->toBe(422)
            ->and($e->getMessage())->toBe('Has alcanzado el máximo de farmacias de tu plan. Amplía tu plan en Mi suscripción.'));
});

it('rechaza un plan por debajo del uso y explica qué sobra', function () {
    $tenant = makeTenant();
    User::factory()->for($tenant)->count(3)->create();
    inTenant($tenant, fn () => Pharmacy::factory()->count(2)->create());

    expect(fn () => app(PlanLimits::class)->assertFits($tenant, new PlanQuantities(1, 0, 2)))
        ->toThrow(fn (ApiException $e) => expect($e->errorCode->value)->toBe('PLAN_BELOW_USAGE')
            ->and($e->getMessage())->toBe('Tu uso actual supera el plan elegido: tienes 2 farmacias (máximo 1) y 3 trabajadores (máximo 2). Elimina lo que sobre antes de reducir el plan.'));
});

it('usa los contadores registrados', function () {
    // El registro es estático y sobrevive entre tests: se restaura siempre, aunque falle la aserción.
    try {
        PlanUsage::registerCounter('centers', fn (): int => 7);
        $tenant = makeTenant();

        expect(app(PlanUsage::class)->for($tenant)->centers)->toBe(7);
    } finally {
        PlanUsage::registerCounter('centers', fn (): int => 0);
    }
});

it('los usuarios desactivados no cuentan: rebajar el plan al número de activos es válido', function () {
    $tenant = makeTenant(['max_users' => 2]);
    makeTenantUser($tenant, role: BaseRole::OWNER);
    makeTenantUser($tenant);
    makeTenantUser($tenant, attributes: ['active' => false]);

    expect(fn () => app(PlanLimits::class)->assertFits($tenant, new PlanQuantities(0, 0, 2)))->not->toThrow(ApiException::class)
        ->and(app(PlanUsage::class)->for($tenant)->users)->toBe(2);
});
