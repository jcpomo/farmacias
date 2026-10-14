<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Permissions\BaseRole;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{tenant: Tenant, owner: User, pharmacist: User}
 */
function auditApiScenario(): array
{
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Pérez']);
    $pharmacist = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil']);

    return compact('tenant', 'owner', 'pharmacist');
}

/**
 * @return list<int>
 */
function auditApiIds(TestResponse $response): array
{
    return array_map('intval', (array) $response->assertOk()->json('data.*.id'));
}

/**
 * Tres registros: L1 del Titular a las 00:30 del 13 en Madrid, L2 del farmacéutico a las 23:30 del 12 en Madrid y L3 de
 * la invitación pública del día 10.
 *
 * @param  array{tenant: Tenant, owner: User, pharmacist: User}  $s
 * @return array{0: int, 1: int, 2: int}
 */
function auditApiLogs(array $s): array
{
    $l3 = makeAuditLog($s['tenant'], [
        'actor_name' => 'Invitación pública', 'event' => 'center.created', 'subject_type' => 'center', 'subject_id' => 9,
        'subject_label' => 'Residencia 100% Olivos',
    ], Carbon::parse('2026-10-10 10:00:00', 'UTC'));
    $l2 = makeAuditLog($s['tenant'], [
        'actor_id' => $s['pharmacist']->id, 'actor_name' => 'Luis Gil', 'event' => 'user.updated', 'subject_type' => 'user',
        'subject_id' => 5, 'subject_label' => 'Ana Ruiz',
    ], Carbon::parse('2026-10-12 21:30:00', 'UTC'));
    $l1 = makeAuditLog($s['tenant'], [
        'actor_id' => $s['owner']->id, 'actor_name' => 'Olga Pérez',
    ], Carbon::parse('2026-10-12 22:30:00', 'UTC'));

    return [$l1->id, $l2->id, $l3->id];
}

it('solo quien tiene audit.view consulta el registro y sus autores', function () {
    $s = auditApiScenario();

    Sanctum::actingAs($s['pharmacist']);
    $this->getJson('/api/audit-logs')->assertForbidden();
    $this->getJson('/api/audit-logs/actors')->assertForbidden();

    Sanctum::actingAs($s['owner']);
    $this->getJson('/api/audit-logs')->assertOk();
    $this->getJson('/api/audit-logs/actors')->assertOk();
});

it('las dos rutas están en el grupo tenant y declaran can:audit.view', function () {
    foreach (['api/audit-logs', 'api/audit-logs/actors'] as $uri) {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === $uri && in_array('GET', $r->methods(), true));

        expect($route)->toBeInstanceOf(RouteDefinition::class)
            ->and($route->gatherMiddleware())->toContain('tenant', 'can:audit.view');
    }
});

it('presenta cada registro con su etiqueta, autor, ficha y cambios, del más nuevo al más antiguo', function () {
    $this->travelTo(Carbon::parse('2026-10-13 09:00:00', 'UTC'));
    $s = auditApiScenario();
    $pharmacy = inTenant($s['tenant'], fn () => Pharmacy::factory()->create(['name' => 'Farmacia Norte']));
    inTenant($s['tenant'], function () use ($s, $pharmacy): void {
        Audit::record('pharmacy.updated', $pharmacy, ['city' => ['old' => 'Valencia', 'new' => 'Alicante'], 'iban' => ['redacted' => true]], $s['owner']);
        Audit::record('user.pharmacies_changed', $s['pharmacist'], ['pharmacies' => ['added' => ['Farmacia Norte'], 'removed' => []]], $s['owner']);
    });
    $public = makeAuditLog($s['tenant'], ['actor_name' => 'Invitación pública', 'event' => 'center.created', 'subject_type' => 'center', 'subject_id' => 4, 'subject_label' => 'Residencia Los Olivos']);
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/audit-logs')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.id', $public->id)
        ->assertJsonPath('data.0.actor', ['id' => null, 'name' => 'Invitación pública'])
        ->assertJsonPath('data.0.changes', []);

    expect($response->json('data.1'))->toMatchArray([
        'event' => 'user.pharmacies_changed',
        'event_label' => 'Farmacias del usuario cambiadas',
        'subject' => ['type' => 'user', 'id' => $s['pharmacist']->id, 'label' => 'Luis Gil'],
        'changes' => [['field' => 'pharmacies', 'label' => 'Farmacias', 'added' => ['Farmacia Norte'], 'removed' => []]],
    ])
        ->and($response->json('data.2'))->toBe([
            'id' => $response->json('data.2.id'),
            'event' => 'pharmacy.updated',
            'event_label' => 'Farmacia editada',
            'actor' => ['id' => $s['owner']->id, 'name' => 'Olga Pérez'],
            'subject' => ['type' => 'pharmacy', 'id' => $pharmacy->id, 'label' => 'Farmacia Norte'],
            'changes' => [
                ['field' => 'city', 'label' => 'Ciudad', 'old' => 'Valencia', 'new' => 'Alicante'],
                ['field' => 'iban', 'label' => 'IBAN', 'redacted' => true],
            ],
            'ip' => '127.0.0.1',
            'created_at' => '2026-10-13T09:00:00+00:00',
        ]);
});

it('filtra por autor, tipo y ficha, evento, fechas en display_timezone y búsqueda', function () {
    $s = auditApiScenario();
    [$l1, $l2, $l3] = auditApiLogs($s);
    Sanctum::actingAs($s['owner']);
    $ids = fn (string $query): array => auditApiIds($this->getJson('/api/audit-logs?'.$query));

    expect($ids(''))->toBe([$l1, $l2, $l3])
        ->and($ids('filter[actor_id]='.$s['owner']->id))->toBe([$l1])
        ->and($ids('filter[subject_type]=user'))->toBe([$l2])
        ->and($ids('filter[subject_type]=user&filter[subject_id]=5'))->toBe([$l2])
        ->and($ids('filter[subject_type]=user&filter[subject_id]=6'))->toBe([])
        ->and($ids('filter[event]=center.created'))->toBe([$l3])
        ->and($ids('filter[from]=2026-10-13'))->toBe([$l1])
        ->and($ids('filter[to]=2026-10-12'))->toBe([$l2, $l3])
        ->and($ids('filter[from]=2026-10-11&filter[to]=2026-10-12'))->toBe([$l2])
        ->and($ids('search=olivos'))->toBe([$l3])
        ->and($ids('search=Luis'))->toBe([$l2])
        ->and($ids('search=_'))->toBe([])
        ->and($ids('per_page=1'))->toBe([$l1]);
});

it('ignora los parámetros malformados y solo un tipo de ficha desconocido responde 422', function () {
    $s = auditApiScenario();
    [$l1, $l2, $l3] = auditApiLogs($s);
    Sanctum::actingAs($s['owner']);
    $all = [$l1, $l2, $l3];

    foreach ([
        'filter[actor_id]=abc', 'filter[subject_id]=5', 'filter[from]=2026-13-45', 'filter[to]=ayer',
        'filter[subject_type][]=user', 'search[]=x', 'sort=actor_name', 'filter=texto',
    ] as $query) {
        expect(auditApiIds($this->getJson('/api/audit-logs?'.$query)))->toBe($all, "Con {$query}");
    }

    $this->getJson('/api/audit-logs?filter[subject_type]=planeta')->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors', ['filter.subject_type' => ['El tipo de ficha no es válido.']]);
});

it('los autores son los usuarios del cliente que aparecen en el registro, también los borrados, por nombre', function () {
    $s = auditApiScenario();
    $ana = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Ana', 'last_name' => 'Ruiz']);
    makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Bea', 'last_name' => 'Mora']);
    foreach ([$s['owner'], $s['pharmacist'], $ana, $s['owner']] as $actor) {
        makeAuditLog($s['tenant'], ['actor_id' => $actor->id, 'actor_name' => Audit::personName($actor)]);
    }
    makeAuditLog($s['tenant'], ['actor_name' => 'Invitación pública']);
    inTenant($s['tenant'], fn () => $ana->delete());
    $other = makeTenant();
    $outsider = makeTenantUser($other, role: BaseRole::OWNER, attributes: ['name' => 'Aitor', 'last_name' => 'Ajeno']);
    makeAuditLog($other, ['actor_id' => $outsider->id, 'actor_name' => 'Aitor Ajeno']);
    Sanctum::actingAs($s['owner']);

    $this->getJson('/api/audit-logs/actors')->assertOk()->assertExactJson(['data' => [
        ['id' => $ana->id, 'name' => 'Ana Ruiz', 'deleted' => true],
        ['id' => $s['pharmacist']->id, 'name' => 'Luis Gil', 'deleted' => false],
        ['id' => $s['owner']->id, 'name' => 'Olga Pérez', 'deleted' => false],
    ]]);
});

it('un cliente no ve los registros ni los autores de otro', function () {
    $victim = auditApiScenario();
    $log = makeAuditLog($victim['tenant'], ['actor_id' => $victim['owner']->id]);
    $intruderTenant = makeTenant();
    $intruder = makeTenantUser($intruderTenant, role: BaseRole::OWNER);
    makeAuditLog($intruderTenant);

    assertTenantIsolation($this, $intruder, $log->id, ['list' => '/api/audit-logs']);

    expect(auditApiIds($this->getJson('/api/audit-logs?filter[actor_id]='.$victim['owner']->id)))->toBe([])
        ->and(auditApiIds($this->getJson('/api/audit-logs?filter[subject_type]=pharmacy&filter[subject_id]=1')))->not->toContain($log->id);
    $this->getJson('/api/audit-logs/actors')->assertOk()->assertExactJson(['data' => []]);
});
