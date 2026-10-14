<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;

/**
 * incidentScenario() (Norte atiende Los Olivos y El Pinar; Ana Ruiz, técnica de Los Olivos; Eva Sanz, de El Pinar) más
 * «Farmacia Sur» con «Residencia Mar Azul» y «Residencia Cerrada» (Norte), borrada después de abrir su incidencia.
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, south: Pharmacy, center: Center, otherCenter: Center, mar: Center, owner: User, pharmacist: User, technician: User, outsider: User, first: Incident}
 */
function panelIncidentScenario(): array
{
    $s = incidentScenario();
    $south = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $mar = makeCenter($s['tenant'], [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    $closed = makeCenter($s['tenant'], [$s['pharmacy']], ['nombre_centro' => 'Residencia Cerrada']);

    $first = makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0001', 'created_at' => '2026-10-10 09:00:00']);
    makeIncident($s['tenant'], $s['otherCenter'], $s['pharmacist'], ['code' => 'INC-2026-0002', 'status' => Incident::STATUS_IN_PROGRESS, 'created_at' => '2026-10-11 09:00:00']);
    makeIncident($s['tenant'], $mar, $s['owner'], ['code' => 'INC-2026-0003', 'created_at' => '2026-10-12 09:00:00']);
    makeIncident($s['tenant'], $s['center'], $s['technician'], ['code' => 'INC-2026-0004', 'status' => Incident::STATUS_RESOLVED, 'created_at' => '2026-10-09 09:00:00']);
    makeIncident($s['tenant'], $closed, $s['owner'], ['code' => 'INC-2026-0005', 'created_at' => '2026-10-08 09:00:00']);

    inTenant($s['tenant'], fn () => $closed->delete());

    return [...$s, 'south' => $south, 'mar' => $mar, 'first' => $first];
}

/**
 * @return array{open: int, in_progress: int, pending: array<int, array<string, mixed>>}
 */
function panelIncidents(Tenant $tenant, User $user, ?Pharmacy $pharmacy = null): array
{
    return inTenant($tenant, fn () => app(DashboardSummary::class)->incidents($user, $pharmacy));
}

it('el Titular ve los recuentos y las pendientes de la más antigua a la más nueva, sin resueltas ni centros borrados', function () {
    $s = panelIncidentScenario();
    $result = panelIncidents($s['tenant'], $s['owner']);

    expect($result['open'])->toBe(2)
        ->and($result['in_progress'])->toBe(1)
        ->and(array_column($result['pending'], 'code'))->toBe(['INC-2026-0001', 'INC-2026-0002', 'INC-2026-0003'])
        ->and($result['pending'][0])->toBe([
            'id' => $s['first']->id,
            'code' => 'INC-2026-0001',
            'title' => 'Nevera de la planta 2 sin frío',
            'status' => 'open',
            'center' => ['id' => $s['center']->id, 'name' => 'Residencia Los Olivos'],
            'created_at' => '2026-10-10T09:00:00+00:00',
        ]);
});

it('con una farmacia, solo las de los centros que atiende', function () {
    $s = panelIncidentScenario();
    $north = panelIncidents($s['tenant'], $s['owner'], $s['pharmacy']);
    $south = panelIncidents($s['tenant'], $s['owner'], $s['south']);

    expect([$north['open'], $north['in_progress']])->toBe([1, 1])
        ->and(array_column($north['pending'], 'code'))->toBe(['INC-2026-0001', 'INC-2026-0002'])
        ->and([$south['open'], $south['in_progress']])->toBe([1, 0])
        ->and(array_column($south['pending'], 'code'))->toBe(['INC-2026-0003']);
});

it('cada persona ve las de sus centros', function () {
    $s = panelIncidentScenario();
    $pharmacist = panelIncidents($s['tenant'], $s['pharmacist']);
    $technician = panelIncidents($s['tenant'], $s['technician']);
    $outsider = panelIncidents($s['tenant'], $s['outsider']);

    expect([$pharmacist['open'], $pharmacist['in_progress']])->toBe([1, 1])
        ->and(array_column($pharmacist['pending'], 'code'))->toBe(['INC-2026-0001', 'INC-2026-0002'])
        ->and([$technician['open'], $technician['in_progress']])->toBe([1, 0])
        ->and(array_column($technician['pending'], 'code'))->toBe(['INC-2026-0001'])
        ->and([$outsider['open'], $outsider['in_progress']])->toBe([0, 1])
        ->and(array_column($outsider['pending'], 'code'))->toBe(['INC-2026-0002']);
});

it('muestra como mucho 5 pendientes, de la más antigua a la más nueva y, a igual fecha, por id', function () {
    $s = incidentScenario();
    $days = ['L1' => '05', 'L2' => '01', 'L3' => '07', 'L4' => '03', 'L5' => '01', 'L6' => '06', 'L7' => '02'];

    foreach ($days as $code => $day) {
        makeIncident($s['tenant'], $s['center'], $s['owner'], ['code' => $code, 'created_at' => "2026-10-{$day} 09:00:00"]);
    }

    makeIncident($s['tenant'], $s['center'], $s['owner'], ['code' => 'R1', 'status' => Incident::STATUS_RESOLVED, 'created_at' => '2026-09-30 09:00:00']);

    $result = panelIncidents($s['tenant'], $s['owner']);

    expect(array_column($result['pending'], 'code'))->toBe(['L2', 'L5', 'L7', 'L4', 'L1'])
        ->and($result['open'])->toBe(7);
});
