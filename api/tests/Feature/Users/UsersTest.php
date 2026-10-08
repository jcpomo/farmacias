<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B. Olga (Titular, en A y B), Pablo (farmacéutico de A) y Diego (conductor de B).
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacistA: User, driverB: User}
 */
function usersScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['name' => 'Olga', 'last_name' => 'Titular']);
    $pharmacistA = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Pablo', 'last_name' => 'Farmacéutico']);
    $driverB = makeTenantUser($tenant, role: BaseRole::DRIVER, attributes: ['name' => 'Diego', 'last_name' => 'Conductor']);
    $owner->pharmacies()->attach([$a->id, $b->id]);
    $pharmacistA->pharmacies()->attach($a->id);
    $driverB->pharmacies()->attach($b->id);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacistA', 'driverB');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function newUserPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'Lucía',
        'last_name' => 'Gómez',
        'email' => 'lucia@farmacia.es',
        'phone' => '600000000',
        'role' => BaseRole::TECHNICIAN,
        'pharmacy_ids' => [],
    ], $overrides);
}

it('el titular lista al personal con su rol, sus farmacias y su estado', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->getJson('/api/users?sort=name')->assertOk()->assertJsonPath('meta.total', 3);
    $diego = collect($response->json('data'))->firstWhere('name', 'Diego');

    expect($response->json('data.0.name'))->toBe('Diego')
        ->and($diego)->toMatchArray([
            'last_name' => 'Conductor',
            'role' => BaseRole::DRIVER,
            'active' => true,
            'has_password' => true,
            'avatar_url' => null,
            'last_login_at' => null,
            'pharmacies' => [['id' => $s['b']->id, 'name' => 'Farmacia B']],
        ]);
});

it('un farmacéutico de A ve solo a quien comparte farmacia con él y no al personal de B', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['pharmacistA']);

    $response = $this->getJson('/api/users?sort=name')->assertOk()->assertJsonPath('meta.total', 2);

    expect(collect($response->json('data'))->pluck('name')->all())->toBe(['Olga', 'Pablo'])
        ->and($response->json('data.0.pharmacies'))->toBe([['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    $this->getJson("/api/users/{$s['driverB']->id}")->assertNotFound();
    $this->getJson("/api/users/{$s['owner']->id}")->assertOk()->assertJsonPath('data.name', 'Olga');
});

it('filtra por rol, farmacia, estado y búsqueda', function () {
    $s = usersScenario();
    makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['name' => 'Inés', 'active' => false]);
    Sanctum::actingAs($s['owner']);

    $names = fn (string $query): array => collect($this->getJson('/api/users?sort=name&'.$query)->assertOk()->json('data'))->pluck('name')->all();

    expect($names('filter[role]='.urlencode(BaseRole::DRIVER)))->toBe(['Diego'])
        ->and($names("filter[pharmacy]={$s['a']->id}"))->toBe(['Olga', 'Pablo'])
        ->and($names('filter[active]=false'))->toBe(['Inés'])
        ->and($names('filter[active]=true'))->toBe(['Diego', 'Olga', 'Pablo'])
        ->and($names('search=pab'))->toBe(['Pablo']);
});

it('filtrar por una farmacia que no se ve no revela quién está en ella', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['pharmacistA']);

    $this->getJson("/api/users?filter[pharmacy]={$s['b']->id}")->assertOk()->assertJsonPath('meta.total', 0);
});

it('el titular da de alta un usuario y se le envía la invitación', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/users', newUserPayload([
        'email' => '  Lucia@Farmacia.ES ',
        'pharmacy_ids' => [$s['b']->id, $s['a']->id],
    ]))->assertCreated()
        ->assertJsonPath('data.email', 'lucia@farmacia.es')
        ->assertJsonPath('data.role', BaseRole::TECHNICIAN)
        ->assertJsonPath('data.active', true)
        ->assertJsonPath('data.has_password', false)
        ->assertJsonPath('data.pharmacies', [
            ['id' => $s['a']->id, 'name' => 'Farmacia A'],
            ['id' => $s['b']->id, 'name' => 'Farmacia B'],
        ]);

    $user = User::query()->findOrFail($response->json('data.id'));
    expect($user->tenant_id)->toBe($s['tenant']->id);
    Notification::assertSentTo($user, SetPasswordNotification::class);
});

it('el email de un usuario desactivado de la misma cuenta responde 409 con sus datos', function () {
    $s = usersScenario();
    $inactive = makeTenantUser($s['tenant'], attributes: ['email' => 'ines@farmacia.es', 'name' => 'Inés', 'last_name' => 'Ruiz', 'active' => false]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['email' => 'INES@farmacia.es']))->assertStatus(409)
        ->assertJsonPath('code', 'USER_EXISTS_INACTIVE')
        ->assertJsonPath('errors', ['user_id' => $inactive->id, 'name' => 'Inés Ruiz']);
});

it('el email de otra cuenta, de un usuario activo o de un super-administrador responde 422 sin revelar de quién es', function () {
    $s = usersScenario();
    makeTenantUser(makeTenant(['name' => 'Farmacia Secreta']), attributes: ['email' => 'ajeno@otra.es']);
    User::factory()->superadmin()->create(['email' => 'root@gesfar.es']);
    Sanctum::actingAs($s['owner']);
    $message = 'Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la desactive o la elimine.';

    foreach (['ajeno@otra.es', $s['pharmacistA']->email, 'root@gesfar.es'] as $email) {
        $response = $this->postJson('/api/users', newUserPayload(['email' => $email]))->assertStatus(422)
            ->assertJsonPath('errors.email.0', $message);
        expect($response->getContent())->not->toContain('Farmacia Secreta');
    }
});

it('el rol tiene que existir en la cuenta', function () {
    $s = usersScenario();
    $other = makeTenant();
    inTenant($other, fn () => Role::query()->create(['name' => 'Repartidor', 'guard_name' => 'web', 'team_id' => $other->id]));
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['role' => 'Inventado']))->assertStatus(422)->assertJsonValidationErrors('role');
    $this->postJson('/api/users', newUserPayload(['role' => 'Repartidor']))->assertStatus(422)->assertJsonValidationErrors('role');
});

it('solo un Titular puede dar el rol Titular', function () {
    $s = usersScenario();
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.create', 'pharmacies.access_all']));

    $this->postJson('/api/users', newUserPayload(['role' => BaseRole::OWNER]))->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'Solo un Titular puede asignar o quitar el rol Titular.');

    Sanctum::actingAs($s['owner']);
    $this->postJson('/api/users', newUserPayload(['role' => BaseRole::OWNER]))->assertCreated();
});

it('no se pueden asignar farmacias de otra cuenta', function () {
    $s = usersScenario();
    $foreign = inTenant(makeTenant(), fn () => Pharmacy::factory()->create());
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => [$foreign->id]]))->assertStatus(422)
        ->assertJsonValidationErrors('pharmacy_ids.0');
});

it('sin pharmacies.access_all solo se asignan farmacias propias, y al menos una', function () {
    $s = usersScenario();
    // Con el rol Técnico: quien no es Titular solo asigna roles cuyos permisos tiene (techo de privilegios).
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.create'], BaseRole::TECHNICIAN);
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($manager);

    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => [$s['b']->id]]))->assertForbidden()
        ->assertJsonPath('message', 'Solo puedes asignar farmacias a las que tienes acceso.');
    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => []]))->assertForbidden()
        ->assertJsonPath('message', 'Asigna al menos una de tus farmacias.');
    $this->postJson('/api/users', newUserPayload(['pharmacy_ids' => [$s['a']->id]]))->assertCreated();
});

it('respeta las plazas del plan, que solo cuentan usuarios activos', function () {
    $s = usersScenario(['max_users' => 3]);
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload())->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');

    $s['driverB']->forceFill(['active' => false])->save();
    $this->postJson('/api/users', newUserPayload())->assertCreated();
});

it('sin users.create no se puede dar de alta', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['pharmacistA']);

    $this->postJson('/api/users', newUserPayload())->assertForbidden();
});

it('valida los datos del alta', function () {
    $s = usersScenario();
    Sanctum::actingAs($s['owner']);

    $this->postJson('/api/users', newUserPayload(['name' => '', 'email' => 'no-es-email', 'pharmacy_ids' => 'x']))->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email', 'pharmacy_ids']);
});

it('aísla los usuarios entre clientes al listar, ver y enlazar farmacias', function () {
    $victim = usersScenario();
    $intruder = usersScenario();

    assertTenantIsolation($this, $intruder['owner'], $victim['pharmacistA']->id, [
        'list' => '/api/users',
        'show' => '/api/users/{id}',
        'link' => [['POST', '/api/users', newUserPayload(['pharmacy_ids' => [$victim['a']->id]]), 'pharmacy_ids.0']],
    ]);
});
