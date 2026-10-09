<?php

declare(strict_types=1);

use App\Models\Pharmacy;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Un Titular delega la gestión de usuarios en un «Encargado» (users.* sin roles.manage). «Administración» tiene
 * roles.manage (más que el Encargado); «Ayudante» es un subconjunto de sus permisos.
 *
 * @return array{tenant: Tenant, pharmacy: Pharmacy, owner: User, manager: User, admin: User, helper: User}
 */
function ceilingScenario(): array
{
    $tenant = makeTenant();
    $pharmacy = inTenant($tenant, fn () => Pharmacy::factory()->create());
    $role = fn (string $name, array $permissions): Role => inTenant($tenant, function () use ($tenant, $name, $permissions): Role {
        $role = Role::query()->create(['name' => $name, 'guard_name' => 'web', 'team_id' => $tenant->id]);
        $role->syncPermissions($permissions);

        return $role;
    });
    $role('Encargado', ['dashboard.view', 'users.view', 'users.create', 'users.update', 'users.delete', 'pharmacies.view']);
    $role('Administración', ['dashboard.view', 'users.view', 'roles.manage']);
    $role('Ayudante', ['dashboard.view', 'users.view']);

    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $manager = makeTenantUser($tenant, role: 'Encargado');
    $admin = makeTenantUser($tenant, role: 'Administración');
    $helper = makeTenantUser($tenant, role: 'Ayudante');

    foreach ([$owner, $manager, $admin, $helper] as $user) {
        $user->pharmacies()->attach($pharmacy->id);
    }

    return compact('tenant', 'pharmacy', 'owner', 'manager', 'admin', 'helper');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ceilingPayload(User $user, string $role, Pharmacy $pharmacy, array $overrides = []): array
{
    return array_replace([
        'name' => $user->name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'role' => $role,
        'pharmacy_ids' => [$pharmacy->id],
    ], $overrides);
}

it('quien no es Titular no da de alta ni asigna un rol con permisos que no tiene', function () {
    $s = ceilingScenario();
    Sanctum::actingAs($s['manager']);
    $newcomer = ['name' => 'Nuevo', 'last_name' => 'Gestor', 'email' => 'nuevo@farmacia.es', 'role' => 'Administración', 'pharmacy_ids' => [$s['pharmacy']->id]];

    $this->postJson('/api/users', $newcomer)->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'No puedes asignar un rol con permisos que tú no tienes.');
    $this->putJson("/api/users/{$s['helper']->id}", ceilingPayload($s['helper'], 'Administración', $s['pharmacy']))->assertForbidden()
        ->assertJsonPath('message', 'No puedes asignar un rol con permisos que tú no tienes.');

    expect(User::query()->where('email', 'nuevo@farmacia.es')->exists())->toBeFalse()
        ->and(inTenant($s['tenant'], fn () => $s['helper']->fresh()?->getRoleNames()->first()))->toBe('Ayudante');
});

it('quien no es Titular no gestiona a un usuario cuyo rol tiene permisos que él no tiene', function () {
    $s = ceilingScenario();
    Sanctum::actingAs($s['manager']);
    $url = "/api/users/{$s['admin']->id}";

    $this->putJson($url, ceilingPayload($s['admin'], 'Administración', $s['pharmacy'], ['email' => 'secuestro@farmacia.es']))->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN')
        ->assertJsonPath('message', 'No puedes gestionar a un usuario con permisos que tú no tienes.');
    $this->postJson("{$url}/deactivate")->assertForbidden();
    $this->postJson("{$url}/activate")->assertForbidden();
    $this->postJson("{$url}/resend-invite")->assertForbidden();
    $this->getJson("{$url}/files")->assertForbidden();
    $this->deleteJson($url)->assertForbidden();
    $this->getJson($url)->assertOk();

    $stored = User::query()->findOrFail($s['admin']->id);
    expect($stored->email)->toBe($s['admin']->email)->and($stored->active)->toBeTrue()->and($stored->trashed())->toBeFalse();
});

it('quien no es Titular gestiona a un usuario cuyo rol es un subconjunto de sus permisos', function () {
    $s = ceilingScenario();
    Sanctum::actingAs($s['manager']);
    $url = "/api/users/{$s['helper']->id}";

    $this->putJson($url, ceilingPayload($s['helper'], 'Ayudante', $s['pharmacy'], ['email' => 'ayudante@farmacia.es']))->assertOk()
        ->assertJsonPath('data.email', 'ayudante@farmacia.es');
    $this->postJson("{$url}/deactivate")->assertOk()->assertJsonPath('data.active', false);
    $this->postJson("{$url}/activate")->assertOk()->assertJsonPath('data.active', true);
    $this->postJson('/api/users', ['name' => 'Otro', 'last_name' => 'Ayudante', 'email' => 'otro@farmacia.es', 'role' => 'Ayudante', 'pharmacy_ids' => [$s['pharmacy']->id]])
        ->assertCreated();
    $this->deleteJson($url)->assertNoContent();
});

it('un Titular asigna cualquier rol y gestiona a cualquier usuario', function () {
    $s = ceilingScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$s['helper']->id}", ceilingPayload($s['helper'], 'Administración', $s['pharmacy']))->assertOk()
        ->assertJsonPath('data.role', 'Administración');
    $this->putJson("/api/users/{$s['admin']->id}", ceilingPayload($s['admin'], 'Administración', $s['pharmacy'], ['email' => 'admin@farmacia.es']))->assertOk();
    $this->postJson("/api/users/{$s['admin']->id}/deactivate")->assertOk();
});

it('GET /roles marca como asignables solo los roles que quien pide puede asignar', function () {
    $s = ceilingScenario();
    $assignable = function (): array {
        return collect($this->getJson('/api/roles')->assertOk()->json('data'))->pluck('assignable', 'name')->all();
    };

    Sanctum::actingAs($s['manager']);
    expect($assignable())->toMatchArray([
        BaseRole::OWNER => false,
        'Administración' => false,
        BaseRole::PHARMACIST => false,
        'Encargado' => true,
        'Ayudante' => true,
    ]);

    Sanctum::actingAs($s['owner']);
    expect(array_unique(array_values($assignable())))->toBe([true]);
});

it('las restricciones (*_assigned_only) no cuentan para el techo de privilegios', function () {
    $s = ceilingScenario();
    $restricted = inTenant($s['tenant'], function () use ($s): Role {
        $role = Role::query()->create(['name' => 'Ayudante restringido', 'guard_name' => 'web', 'team_id' => $s['tenant']->id]);
        $role->syncPermissions(['dashboard.view', 'users.view', 'centers.view_assigned_only', 'shipments.view_assigned_only']);

        return $role;
    });

    expect(inTenant($s['tenant'], fn () => RoleCeiling::canAssign($s['manager'], $restricted)))->toBeTrue();
});
