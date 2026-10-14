<?php

declare(strict_types=1);

use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Dashboard\DashboardSummary;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Martes 13/10/2026 a las 08:00 UTC. Norte atiende Los Olivos; Sur, Mar Azul. Luis Gil (farmacéutico), Ana Ruiz
 * (técnica de Los Olivos) y Rubén Mora (conductor) son de Norte. Albaranes de hoy: 0001 pendiente de Rubén en Los
 * Olivos a las 09:00, 0002 borrador de Rubén en Los Olivos a las 10:00 y 0003 pendiente sin conductor en Mar Azul a las
 * 11:00. Incidencias: 0001 abierta en Los Olivos (10/10) y 0002 en curso en Mar Azul (11/10).
 *
 * @return array{tenant: Tenant, north: Pharmacy, south: Pharmacy, olivos: Center, mar: Center, owner: User, pharmacist: User, technician: User, driver: User, first: Shipment, third: Shipment, i1: Incident, i2: Incident}
 */
function dashboardApiScenario(): array
{
    $tenant = makeTenant();
    $north = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    $south = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia Sur']));
    $olivos = makeCenter($tenant, [$north], ['nombre_centro' => 'Residencia Los Olivos']);
    $mar = makeCenter($tenant, [$south], ['nombre_centro' => 'Residencia Mar Azul']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);
    $technician = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    $driver = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Rubén', 'last_name' => 'Mora']);

    foreach ([$pharmacist, $technician, $driver] as $user) {
        $user->pharmacies()->attach($north->id);
    }

    $technician->centers()->attach($olivos->id);

    $first = makeShipment($tenant, $north, $olivos, ['code' => 'ALB-2026-0001', 'status' => Shipment::STATUS_PENDING, 'driver_id' => $driver->id, 'scheduled_at' => '2026-10-13 09:00:00']);
    makeShipment($tenant, $north, $olivos, ['code' => 'ALB-2026-0002', 'status' => Shipment::STATUS_DRAFT, 'driver_id' => $driver->id, 'scheduled_at' => '2026-10-13 10:00:00']);
    $third = makeShipment($tenant, $south, $mar, ['code' => 'ALB-2026-0003', 'status' => Shipment::STATUS_PENDING, 'scheduled_at' => '2026-10-13 11:00:00']);

    $i1 = makeIncident($tenant, $olivos, $technician, ['code' => 'INC-2026-0001', 'created_at' => '2026-10-10 09:00:00']);
    $i2 = makeIncident($tenant, $mar, $owner, ['code' => 'INC-2026-0002', 'status' => Incident::STATUS_IN_PROGRESS, 'created_at' => '2026-10-11 09:00:00']);

    return compact('tenant', 'north', 'south', 'olivos', 'mar', 'owner', 'pharmacist', 'technician', 'driver', 'first', 'third', 'i1', 'i2');
}

/**
 * @return TestResponse<JsonResponse>
 */
function dashboardFor(User $user, string $query = ''): TestResponse
{
    Sanctum::actingAs($user);

    return test()->getJson('/api/dashboard'.($query === '' ? '' : '?'.$query));
}

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-13 08:00:00', 'UTC'));
});

it('el Titular recibe los tres bloques con la forma del contrato', function () {
    $s = dashboardApiScenario();
    $counts = array_merge(array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0), ['draft' => 1, 'pending' => 2]);

    dashboardFor($s['owner'])->assertOk()->assertExactJson(['data' => [
        'shipments' => [
            'today' => $counts,
            'week' => $counts,
            'in_transit_now' => 0,
            'upcoming' => [
                [
                    'id' => $s['first']->id, 'code' => 'ALB-2026-0001', 'status' => 'pending',
                    'center' => ['id' => $s['olivos']->id, 'name' => 'Residencia Los Olivos'],
                    'scheduled_at' => '2026-10-13T09:00:00+00:00',
                    'driver' => ['id' => $s['driver']->id, 'name' => 'Rubén Mora'],
                ],
                [
                    'id' => $s['third']->id, 'code' => 'ALB-2026-0003', 'status' => 'pending',
                    'center' => ['id' => $s['mar']->id, 'name' => 'Residencia Mar Azul'],
                    'scheduled_at' => '2026-10-13T11:00:00+00:00',
                    'driver' => null,
                ],
            ],
        ],
        'incidents' => [
            'open' => 1,
            'in_progress' => 1,
            'pending' => [
                [
                    'id' => $s['i1']->id, 'code' => 'INC-2026-0001', 'title' => 'Nevera de la planta 2 sin frío', 'status' => 'open',
                    'center' => ['id' => $s['olivos']->id, 'name' => 'Residencia Los Olivos'],
                    'created_at' => '2026-10-10T09:00:00+00:00',
                ],
                [
                    'id' => $s['i2']->id, 'code' => 'INC-2026-0002', 'title' => 'Nevera de la planta 2 sin frío', 'status' => 'in_progress',
                    'center' => ['id' => $s['mar']->id, 'name' => 'Residencia Mar Azul'],
                    'created_at' => '2026-10-11T09:00:00+00:00',
                ],
            ],
        ],
        'counts' => ['centers' => 2, 'pharmacies' => 2, 'users' => 4],
    ]]);
});

it('el farmacéutico ve lo de su farmacia', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['pharmacist'])->assertOk()
        ->assertJsonPath('data.shipments.today.draft', 1)
        ->assertJsonPath('data.shipments.today.pending', 1)
        ->assertJsonPath('data.shipments.upcoming.*.code', ['ALB-2026-0001'])
        ->assertJsonPath('data.incidents.open', 1)
        ->assertJsonPath('data.incidents.in_progress', 0)
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0001'])
        ->assertJsonPath('data.counts', ['centers' => 1, 'pharmacies' => 1, 'users' => 3]);
});

it('la técnica no recibe albaranes y solo ve las incidencias y centros asignados', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['technician'])->assertOk()
        ->assertJsonPath('data.shipments', null)
        ->assertJsonPath('data.incidents.open', 1)
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0001'])
        ->assertJsonPath('data.counts', ['centers' => 1, 'pharmacies' => null, 'users' => null]);
});

it('el conductor solo ve sus albaranes, sin borradores, y ningún otro bloque', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['driver'])->assertOk()
        ->assertJsonPath('data.shipments.today.draft', 0)
        ->assertJsonPath('data.shipments.today.pending', 1)
        ->assertJsonPath('data.shipments.upcoming.*.code', ['ALB-2026-0001'])
        ->assertJsonPath('data.incidents', null)
        ->assertJsonPath('data.counts', ['centers' => null, 'pharmacies' => null, 'users' => null]);
});

it('con solo dashboard.view todos los bloques van vacíos de permiso', function () {
    $s = dashboardApiScenario();
    $viewer = makeTenantUser($s['tenant'], ['dashboard.view']);

    dashboardFor($viewer)->assertOk()->assertExactJson(['data' => [
        'shipments' => null,
        'incidents' => null,
        'counts' => ['centers' => null, 'pharmacies' => null, 'users' => null],
    ]]);
});

it('sin dashboard.view es 403 y sin sesión 401', function () {
    $s = dashboardApiScenario();
    $user = makeTenantUser($s['tenant'], ['shipments.view', 'incidents.view']);

    // Primero sin sesión: Sanctum::actingAs deja el usuario fijado para el resto de la prueba.
    $this->getJson('/api/dashboard')->assertUnauthorized();

    dashboardFor($user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

it('con el filtro de farmacia, cada bloque se limita a ella salvo las farmacias', function () {
    $s = dashboardApiScenario();

    dashboardFor($s['owner'], "filter[pharmacy_id]={$s['south']->id}")->assertOk()
        ->assertJsonPath('data.shipments.today.pending', 1)
        ->assertJsonPath('data.shipments.today.draft', 0)
        ->assertJsonPath('data.shipments.upcoming.*.code', ['ALB-2026-0003'])
        ->assertJsonPath('data.incidents.open', 0)
        ->assertJsonPath('data.incidents.in_progress', 1)
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0002'])
        ->assertJsonPath('data.counts', ['centers' => 1, 'pharmacies' => 2, 'users' => 0]);

    // La técnica puede filtrar por su farmacia aunque no tenga pharmacies.view.
    dashboardFor($s['technician'], "filter[pharmacy_id]={$s['north']->id}")->assertOk()
        ->assertJsonPath('data.incidents.pending.*.code', ['INC-2026-0001'])
        ->assertJsonPath('data.counts.centers', 1);
});

it('una farmacia que no se ve, de otro cliente o en la papelera es 422 en pharmacy_id', function () {
    $s = dashboardApiScenario();
    $trashed = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Antigua']));
    inTenant($s['tenant'], fn () => $trashed->delete());

    dashboardFor($s['pharmacist'], "filter[pharmacy_id]={$s['south']->id}")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('pharmacy_id');

    dashboardFor($s['technician'], "filter[pharmacy_id]={$s['south']->id}")->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_id');

    dashboardFor($s['owner'], "filter[pharmacy_id]={$trashed->id}")->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_id');

    $other = makeTenant();
    $intruder = makeTenantUser($other, role: BaseRole::OWNER);

    assertTenantIsolation($this, $intruder, $s['north']->id, [
        'link' => [['GET', '/api/dashboard?filter[pharmacy_id]={id}', [], 'pharmacy_id']],
    ]);
});

it('un filtro malformado es 422 si es texto y se ignora si está vacío o no es texto', function (string $query, int $status) {
    $s = dashboardApiScenario();
    $response = dashboardFor($s['owner'], $query)->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonValidationErrors('pharmacy_id');
    } else {
        // Igual que sin filtro: los dos albaranes pendientes de hoy de ambas farmacias.
        $response->assertJsonPath('data.shipments.today.pending', 2)
            ->assertJsonPath('data.counts.centers', 2);
    }
})->with([
    'texto' => ['filter[pharmacy_id]=abc', 422],
    'cero' => ['filter[pharmacy_id]=0', 422],
    'negativo' => ['filter[pharmacy_id]=-1', 422],
    'enorme' => ['filter[pharmacy_id]=99999999999999999999', 422],
    'array' => ['filter[pharmacy_id][]=1', 200],
    'vacío' => ['filter[pharmacy_id]=', 200],
    'sin filter' => ['pharmacy_id=abc', 200],
]);

it('el farmacéutico sin farmacias recibe todo a cero y no puede filtrar', function () {
    $s = dashboardApiScenario();
    $lonely = makeTenantUser($s['tenant'], role: BaseRole::PHARMACIST);
    $zero = array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0);

    dashboardFor($lonely)->assertOk()
        ->assertJsonPath('data.shipments.today', $zero)
        ->assertJsonPath('data.shipments.week', $zero)
        ->assertJsonPath('data.shipments.in_transit_now', 0)
        ->assertJsonPath('data.shipments.upcoming', [])
        ->assertJsonPath('data.incidents', ['open' => 0, 'in_progress' => 0, 'pending' => []])
        ->assertJsonPath('data.counts', ['centers' => 0, 'pharmacies' => 0, 'users' => 1]);

    dashboardFor($lonely, "filter[pharmacy_id]={$s['north']->id}")->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_id');
});

it('el Titular de otro cliente no ve nada de este', function () {
    dashboardApiScenario();
    $other = makeTenant();
    $intruder = makeTenantUser($other, role: BaseRole::OWNER);

    dashboardFor($intruder)->assertOk()
        ->assertJsonPath('data.shipments.today', array_fill_keys(DashboardSummary::SHIPMENT_STATUSES, 0))
        ->assertJsonPath('data.shipments.upcoming', [])
        ->assertJsonPath('data.incidents.pending', [])
        ->assertJsonPath('data.counts', ['centers' => 0, 'pharmacies' => 0, 'users' => 1]);
});

it('la ruta está en el grupo tenant y exige dashboard.view', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === 'api/dashboard');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toContain('GET')
        ->and($route->gatherMiddleware())->toContain('auth:sanctum', 'tenant', 'can:dashboard.view');
});
