<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;
use App\Support\Permissions\BaseRole;

/**
 * incidentScenario() más: «Farmacia Sur» con «Residencia Mar Azul» y Pedro Sur (farmacéutico de Sur); centros de Norte
 * que no cuentan (inactivo, pendiente y en la papelera); una farmacia en la papelera; un farmacéutico inactivo, una
 * técnica borrada (sigue active) y un Super-administrador.
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, south: Pharmacy, owner: User, pharmacist: User, technician: User, outsider: User}
 */
function panelCountsScenario(): array
{
    $s = incidentScenario();
    $tenant = $s['tenant'];
    $south = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    makeCenter($tenant, [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    makeCenter($tenant, [$s['pharmacy']], ['nombre_centro' => 'Residencia Cerrada', 'status' => Center::STATUS_INACTIVE]);
    makeCenter($tenant, [$s['pharmacy']], ['nombre_centro' => 'Residencia Nueva', 'status' => Center::STATUS_PENDING]);
    $old = makeCenter($tenant, [$s['pharmacy']], ['nombre_centro' => 'Residencia Vieja']);
    $closedPharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Antigua']));

    inTenant($tenant, function () use ($old, $closedPharmacy): void {
        $old->delete();
        $closedPharmacy->delete();
    });

    $southPharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pedro', 'last_name' => 'Sur']);
    $southPharmacist->pharmacies()->attach($south->id);
    $inactive = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['active' => false]);
    $inactive->pharmacies()->attach($s['pharmacy']->id);
    $deleted = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $deleted->pharmacies()->attach($s['pharmacy']->id);
    $deleted->delete();
    User::factory()->superadmin()->create();

    return [...$s, 'south' => $south];
}

/**
 * @return array{centers: int|null, pharmacies: int|null, users: int|null}
 */
function panelCounts(Tenant $tenant, User $user, ?Pharmacy $pharmacy = null): array
{
    return inTenant($tenant, fn () => app(DashboardSummary::class)->counts($user, $pharmacy));
}

it('el Titular cuenta los centros activos, las farmacias vivas y los usuarios activos del cliente', function () {
    $s = panelCountsScenario();

    expect(panelCounts($s['tenant'], $s['owner']))->toBe(['centers' => 3, 'pharmacies' => 2, 'users' => 5]);
});

it('con una farmacia, los centros que atiende y los usuarios asignados; las farmacias no cambian', function () {
    $s = panelCountsScenario();

    expect(panelCounts($s['tenant'], $s['owner'], $s['pharmacy']))->toBe(['centers' => 2, 'pharmacies' => 2, 'users' => 3])
        ->and(panelCounts($s['tenant'], $s['owner'], $s['south']))->toBe(['centers' => 1, 'pharmacies' => 2, 'users' => 1]);
});

it('el farmacéutico cuenta lo de su farmacia', function () {
    $s = panelCountsScenario();

    expect(panelCounts($s['tenant'], $s['pharmacist']))->toBe(['centers' => 2, 'pharmacies' => 1, 'users' => 3]);
});

it('cada recuento es null sin su permiso de ver; la técnica solo cuenta sus centros asignados', function () {
    $s = panelCountsScenario();
    $nothing = makeTenantUser($s['tenant'], ['dashboard.view']);

    expect(panelCounts($s['tenant'], $s['technician']))->toBe(['centers' => 1, 'pharmacies' => null, 'users' => null])
        ->and(panelCounts($s['tenant'], $nothing))->toBe(['centers' => null, 'pharmacies' => null, 'users' => null]);
});
