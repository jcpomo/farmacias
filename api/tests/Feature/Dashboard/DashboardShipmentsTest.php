<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Carbon;

/**
 * Albaranes del panel con el reloj en el martes 13/10/2026 a las 08:00 UTC (10:00 en Madrid): hoy es [12/10 22:00,
 * 13/10 22:00) UTC y la semana, [11/10 22:00, 18/10 22:00) UTC. Norte atiende Los Olivos y El Pinar; Sur, Mar Azul.
 * Rubén Mora es conductor de Norte. El 0009 está en la papelera.
 *
 * @return array{tenant: Tenant, north: Pharmacy, south: Pharmacy, olivos: Center, pinar: Center, mar: Center, owner: User, driver: User}
 */
function panelShipmentScenario(): array
{
    $tenant = makeTenant();
    $north = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $south = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $olivos = makeCenter($tenant, [$north], ['nombre_centro' => 'Residencia Los Olivos']);
    $pinar = makeCenter($tenant, [$north], ['nombre_centro' => 'Residencia El Pinar']);
    $mar = makeCenter($tenant, [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Rubén', 'last_name' => 'Mora']);
    $driver->pharmacies()->attach($north->id);

    $rows = [
        // número, farmacia, centro, estado, conductor, scheduled_at (UTC)
        ['0001', $north, $olivos, Shipment::STATUS_PENDING, $driver, '2026-10-13 09:00:00'],
        ['0002', $north, $pinar, Shipment::STATUS_IN_TRANSIT, $driver, '2026-10-13 07:00:00'],
        ['0003', $north, $olivos, Shipment::STATUS_DRAFT, $driver, '2026-10-13 10:00:00'],
        ['0004', $north, $olivos, Shipment::STATUS_DELIVERED, $driver, '2026-10-13 06:00:00'],
        ['0005', $south, $mar, Shipment::STATUS_PENDING, null, '2026-10-13 11:00:00'],
        ['0006', $north, $olivos, Shipment::STATUS_PENDING, null, '2026-10-13 12:00:00'],
        ['0007', $north, $olivos, Shipment::STATUS_PENDING, $driver, '2026-10-15 09:00:00'],
        ['0008', $north, $olivos, Shipment::STATUS_IN_TRANSIT, $driver, '2026-10-12 15:00:00'],
        ['0009', $north, $olivos, Shipment::STATUS_CANCELLED, $driver, '2026-10-13 09:30:00'],
        ['0010', $south, $mar, Shipment::STATUS_FAILED, null, '2026-10-20 09:00:00'],
        // Domingo 11/10 a las 23:59:59 en Madrid: semana anterior.
        ['0011', $north, $olivos, Shipment::STATUS_RETURNED, null, '2026-10-11 21:59:59'],
        // Martes 13/10 a las 00:00 en Madrid: primer instante de hoy.
        ['0012', $north, $pinar, Shipment::STATUS_FAILED, null, '2026-10-12 22:00:00'],
        // Miércoles 14/10 a las 00:00 en Madrid: ya no es hoy, sí esta semana.
        ['0013', $north, $pinar, Shipment::STATUS_CANCELLED, null, '2026-10-13 22:00:00'],
        // Domingo 18/10 a las 23:59:59 en Madrid: último instante de la semana.
        ['0014', $north, $olivos, Shipment::STATUS_DELIVERED, $driver, '2026-10-18 21:59:59'],
    ];

    foreach ($rows as [$number, $pharmacy, $center, $status, $assignee, $at]) {
        makeShipment($tenant, $pharmacy, $center, [
            'code' => "ALB-2026-{$number}", 'status' => $status, 'driver_id' => $assignee?->id, 'scheduled_at' => $at,
        ]);
    }

    inTenant($tenant, fn () => Shipment::query()->where('code', 'ALB-2026-0009')->firstOrFail()->delete());

    return compact('tenant', 'north', 'south', 'olivos', 'pinar', 'mar', 'owner', 'driver');
}

/**
 * Recuentos por estado con todas las claves, en el orden del contrato, y los no indicados a cero.
 *
 * @param  array<string, int>  $nonZero
 * @return array<string, int>
 */
function panelStatusCounts(array $nonZero = []): array
{
    return array_merge(array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0), $nonZero);
}

/**
 * @return array{today: array<string, int>, week: array<string, int>, in_transit_now: int, upcoming: array<int, array<string, mixed>>}
 */
function panelShipments(Tenant $tenant, User $user, ?Pharmacy $pharmacy = null): array
{
    return inTenant($tenant, fn () => app(DashboardSummary::class)->shipments($user, $pharmacy));
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-13 08:00:00', 'UTC'));
});

it('el Titular ve los recuentos de hoy y de la semana por estado, sin la papelera', function () {
    $s = panelShipmentScenario();
    $result = panelShipments($s['tenant'], $s['owner']);

    expect($result['today'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 3, 'in_transit' => 1, 'delivered' => 1, 'failed' => 1]))
        ->and($result['week'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 4, 'in_transit' => 2, 'delivered' => 2, 'failed' => 1, 'cancelled' => 1]))
        ->and($result['in_transit_now'])->toBe(2);
});

it('los próximos de hoy son los pendientes o en ruta, por hora, con la forma del contrato', function () {
    $s = panelShipmentScenario();
    $result = panelShipments($s['tenant'], $s['owner']);

    expect(array_column($result['upcoming'], 'code'))->toBe(['ALB-2026-0002', 'ALB-2026-0001', 'ALB-2026-0005', 'ALB-2026-0006']);

    $first = inTenant($s['tenant'], fn () => Shipment::query()->where('code', 'ALB-2026-0002')->firstOrFail());

    expect($result['upcoming'][0])->toBe([
        'id' => $first->id,
        'code' => 'ALB-2026-0002',
        'status' => 'in_transit',
        'center' => ['id' => $s['pinar']->id, 'name' => 'Residencia El Pinar'],
        'scheduled_at' => '2026-10-13T07:00:00+00:00',
        'driver' => ['id' => $s['driver']->id, 'name' => 'Rubén Mora'],
    ])->and($result['upcoming'][2]['driver'])->toBeNull();
});

it('con una farmacia, solo cuentan sus albaranes', function () {
    $s = panelShipmentScenario();
    $north = panelShipments($s['tenant'], $s['owner'], $s['north']);
    $south = panelShipments($s['tenant'], $s['owner'], $s['south']);

    expect($north['today'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 2, 'in_transit' => 1, 'delivered' => 1, 'failed' => 1]))
        ->and($north['week'])->toBe(panelStatusCounts(['draft' => 1, 'pending' => 3, 'in_transit' => 2, 'delivered' => 2, 'failed' => 1, 'cancelled' => 1]))
        ->and($north['in_transit_now'])->toBe(2)
        ->and(array_column($north['upcoming'], 'code'))->toBe(['ALB-2026-0002', 'ALB-2026-0001', 'ALB-2026-0006'])
        ->and($south['today'])->toBe(panelStatusCounts(['pending' => 1]))
        ->and($south['week'])->toBe(panelStatusCounts(['pending' => 1]))
        ->and($south['in_transit_now'])->toBe(0)
        ->and(array_column($south['upcoming'], 'code'))->toBe(['ALB-2026-0005']);
});

it('el conductor solo cuenta los suyos y nunca los borradores', function () {
    $s = panelShipmentScenario();
    $result = panelShipments($s['tenant'], $s['driver']);

    expect($result['today'])->toBe(panelStatusCounts(['pending' => 1, 'in_transit' => 1, 'delivered' => 1]))
        ->and($result['week'])->toBe(panelStatusCounts(['pending' => 2, 'in_transit' => 2, 'delivered' => 2]))
        ->and($result['in_transit_now'])->toBe(2)
        ->and(array_column($result['upcoming'], 'code'))->toBe(['ALB-2026-0002', 'ALB-2026-0001']);
});

it('muestra como mucho 5 próximos, por hora y, a igual hora, por id', function () {
    $s = panelShipmentScenario();
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    foreach (['L1' => '12:00', 'L2' => '08:00', 'L3' => '15:00', 'L4' => '09:00', 'L5' => '08:00', 'L6' => '20:00', 'L7' => '10:00'] as $code => $time) {
        makeShipment($tenant, $pharmacy, $center, ['code' => $code, 'status' => Shipment::STATUS_PENDING, 'scheduled_at' => "2026-10-13 {$time}:00"]);
    }

    expect(array_column(panelShipments($tenant, $owner)['upcoming'], 'code'))->toBe(['L2', 'L5', 'L4', 'L7', 'L1'])
        ->and(panelShipments($tenant, $owner)['today'])->toBe(panelStatusCounts(['pending' => 7]))
        // El otro cliente no se mezcla.
        ->and(panelShipments($s['tenant'], $s['owner'])['today']['pending'])->toBe(3);
});

it('un albarán sin centro sale con center null', function () {
    $s = panelShipmentScenario();
    makeShipment($s['tenant'], $s['north'], $s['olivos'], [
        'code' => 'ALB-2026-0099', 'status' => Shipment::STATUS_PENDING, 'center_id' => null, 'scheduled_at' => '2026-10-13 21:00:00',
    ]);

    $upcoming = panelShipments($s['tenant'], $s['owner'])['upcoming'];

    expect(end($upcoming))->toMatchArray(['code' => 'ALB-2026-0099', 'center' => null]);
});

it('el día del cambio de hora cuenta 25 horas y la semana acaba el lunes a las 00:00 de Madrid', function () {
    $this->travelTo(Carbon::parse('2026-10-25 12:00:00', 'UTC'));
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $center = makeCenter($tenant, [$pharmacy]);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);

    $rows = [
        'D1' => '2026-10-25 22:30:00', // domingo 23:30 (UTC+1): hoy y semana
        'D2' => '2026-10-25 23:00:00', // lunes 26 a las 00:00: ni hoy ni semana
        'D3' => '2026-10-24 21:59:00', // sábado 23:59 (UTC+2): semana, no hoy
        'D4' => '2026-10-18 22:00:00', // lunes 19 a las 00:00: primer instante de la semana
        'D5' => '2026-10-18 21:59:59', // domingo 18 a las 23:59:59: semana anterior
    ];

    foreach ($rows as $code => $at) {
        makeShipment($tenant, $pharmacy, $center, ['code' => $code, 'status' => Shipment::STATUS_PENDING, 'scheduled_at' => $at]);
    }

    $result = panelShipments($tenant, $owner);

    expect($result['today'])->toBe(panelStatusCounts(['pending' => 1]))
        ->and($result['week'])->toBe(panelStatusCounts(['pending' => 3]))
        ->and(array_column($result['upcoming'], 'code'))->toBe(['D1']);
});
