<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Services\Users\UserService;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanUsage;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(fn () => Notification::fake());

/**
 * Farmacias A y B: Titular (A y B), farmacéutico de A y técnico de A y B.
 *
 * @param  array<string, mixed>  $tenantAttributes
 * @return array{tenant: Tenant, a: Pharmacy, b: Pharmacy, owner: User, pharmacistA: User, technicianAB: User}
 */
function lifecycleScenario(array $tenantAttributes = []): array
{
    $tenant = makeTenant($tenantAttributes);
    $a = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia A']));
    $b = inTenant($tenant, fn () => Pharmacy::factory()->create(['name' => 'Farmacia B']));
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $pharmacistA = makeTenantUser($tenant, role: BaseRole::PHARMACIST);
    $technicianAB = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);
    $owner->pharmacies()->attach([$a->id, $b->id]);
    $pharmacistA->pharmacies()->attach($a->id);
    $technicianAB->pharmacies()->attach([$a->id, $b->id]);

    return compact('tenant', 'a', 'b', 'owner', 'pharmacistA', 'technicianAB');
}

/**
 * @param  list<int>  $pharmacyIds
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function editUserPayload(User $user, string $role, array $pharmacyIds, array $overrides = []): array
{
    return array_replace([
        'name' => $user->name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'role' => $role,
        'pharmacy_ids' => $pharmacyIds,
    ], $overrides);
}

function inviteTokenFor(User $user): string
{
    $token = '';
    Notification::assertSentTo($user, SetPasswordNotification::class, function (SetPasswordNotification $notification) use (&$token): bool {
        $token = $notification->token;

        return true;
    });

    return $token;
}

/**
 * @return list<int>
 */
function pharmacyIdsOf(User $user): array
{
    return DB::table('pharmacy_user')->where('user_id', $user->id)->orderBy('pharmacy_id')->pluck('pharmacy_id')
        ->map(fn ($id): int => (int) $id)->all();
}

function roleOf(User $user): ?string
{
    return inTenant($user->tenant, fn () => $user->fresh()?->getRoleNames()->first());
}

it('el titular edita los datos, el rol y las farmacias de un usuario', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$s['pharmacistA']->id}", editUserPayload($s['pharmacistA'], BaseRole::TECHNICIAN, [$s['b']->id], ['name' => 'Pablo', 'phone' => '611222333']))
        ->assertOk()
        ->assertJsonPath('data.name', 'Pablo')
        ->assertJsonPath('data.phone', '611222333')
        ->assertJsonPath('data.role', BaseRole::TECHNICIAN)
        ->assertJsonPath('data.pharmacies', [['id' => $s['b']->id, 'name' => 'Farmacia B']]);

    expect(roleOf($s['pharmacistA']))->toBe(BaseRole::TECHNICIAN)
        ->and(pharmacyIdsOf($s['pharmacistA']))->toBe([$s['b']->id]);
});

it('nadie puede cambiar su propio rol, pero sí sus datos', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['owner']);
    $ids = [$s['a']->id, $s['b']->id];

    $this->putJson("/api/users/{$s['owner']->id}", editUserPayload($s['owner'], BaseRole::PHARMACIST, $ids))->assertForbidden()
        ->assertJsonPath('message', 'No puedes cambiar tu propio rol.');
    $this->putJson("/api/users/{$s['owner']->id}", editUserPayload($s['owner'], BaseRole::OWNER, $ids, ['phone' => '699']))->assertOk()
        ->assertJsonPath('data.phone', '699');
});

it('solo un Titular asigna o quita el rol Titular', function () {
    $s = lifecycleScenario();
    $second = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all'], BaseRole::PHARMACIST));

    $this->putJson("/api/users/{$s['pharmacistA']->id}", editUserPayload($s['pharmacistA'], BaseRole::OWNER, [$s['a']->id]))->assertForbidden()
        ->assertJsonPath('message', 'Solo un Titular puede asignar o quitar el rol Titular.');
    $this->putJson("/api/users/{$second->id}", editUserPayload($second, BaseRole::PHARMACIST, []))->assertForbidden()
        ->assertJsonPath('message', 'Solo un Titular puede gestionar a otro Titular.');

    expect(roleOf($second))->toBe(BaseRole::OWNER)
        ->and(roleOf($s['pharmacistA']))->toBe(BaseRole::PHARMACIST);
});

it('quien no ve todas las farmacias conserva las farmacias ajenas del usuario que edita', function () {
    $s = lifecycleScenario();
    $c = inTenant($s['tenant'], fn () => Pharmacy::factory()->create());
    // Con el rol Técnico: quien no es Titular solo gestiona a usuarios cuyo rol no le supera (techo de privilegios).
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.update'], BaseRole::TECHNICIAN);
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($manager);
    $url = "/api/users/{$s['technicianAB']->id}";

    $this->putJson($url, editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['a']->id]))->assertOk()
        ->assertJsonPath('data.pharmacies', [['id' => $s['a']->id, 'name' => 'Farmacia A']]);
    expect(pharmacyIdsOf($s['technicianAB']))->toBe([$s['a']->id, $s['b']->id]);

    $this->putJson($url, editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['a']->id, $c->id]))->assertForbidden()
        ->assertJsonPath('message', 'Solo puedes asignar farmacias a las que tienes acceso.');
    $this->putJson($url, editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['b']->id]))->assertForbidden()
        ->assertJsonPath('message', 'Asigna al menos una de tus farmacias.');
    expect(pharmacyIdsOf($s['technicianAB']))->toBe([$s['a']->id, $s['b']->id]);
});

it('cambiar el email a uno ocupado responde 422 y a uno libre se guarda normalizado', function () {
    $s = lifecycleScenario();
    makeTenantUser(makeTenant(), attributes: ['email' => 'ocupado@otra.es']);
    Sanctum::actingAs($s['owner']);
    $url = "/api/users/{$s['pharmacistA']->id}";

    $this->putJson($url, editUserPayload($s['pharmacistA'], BaseRole::PHARMACIST, [$s['a']->id], ['email' => 'ocupado@otra.es']))->assertStatus(422)
        ->assertJsonPath('errors.email.0', UserService::EMAIL_TAKEN);
    $this->putJson($url, editUserPayload($s['pharmacistA'], BaseRole::PHARMACIST, [$s['a']->id], ['email' => 'Nuevo@Farmacia.es']))->assertOk()
        ->assertJsonPath('data.email', 'nuevo@farmacia.es');
});

it('desactivar revoca los tokens y libera la plaza, y nadie se desactiva a sí mismo', function () {
    $s = lifecycleScenario();
    $s['pharmacistA']->createToken('web');
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$s['pharmacistA']->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);

    expect($s['pharmacistA']->tokens()->count())->toBe(0)
        ->and(app(PlanUsage::class)->for($s['tenant'])->users)->toBe(2);
    $this->postJson("/api/users/{$s['owner']->id}/deactivate")->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'No puedes desactivar tu propio usuario.');
});

it('no se puede desactivar ni borrar al último Titular activo', function () {
    $s = lifecycleScenario();
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.update', 'users.delete', 'pharmacies.access_all']);
    $lastOwner = fn (Closure $action) => expect($action)->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe(ErrorCode::LastOwner)
        ->and($e->getMessage())->toBe('La cuenta debe tener al menos un Titular activo.'));

    // La política deja pasar solo a un Titular hacia otro Titular; la regla del último Titular se prueba en el servicio.
    inTenant($s['tenant'], function () use ($s, $manager, $lastOwner): void {
        $service = app(UserService::class);
        $lastOwner(fn () => $service->deactivate($s['owner'], $manager));
        $lastOwner(fn () => $service->delete($s['owner'], $manager));

        makeTenantUser($s['tenant'], role: BaseRole::OWNER);
        expect($service->deactivate($s['owner'], $manager)->active)->toBeFalse();
    });
});

it('por HTTP, un Titular no se desactiva a sí mismo aunque sea el único activo, pero sí edita sus datos', function () {
    $s = lifecycleScenario();
    $second = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    $s['owner']->forceFill(['active' => false])->save();
    Sanctum::actingAs($second);

    $this->postJson("/api/users/{$second->id}/deactivate")->assertStatus(422)->assertJsonPath('message', 'No puedes desactivar tu propio usuario.');
    $this->putJson("/api/users/{$second->id}", editUserPayload($second, BaseRole::OWNER, []))->assertOk();
});

it('regla del último Titular: un actor con el rol Titular desactualizado no puede quitárselo al otro Titular (secuencial, no prueba el bloqueo)', function () {
    $s = lifecycleScenario();
    $second = makeTenantUser($s['tenant'], role: BaseRole::OWNER);

    inTenant($s['tenant'], function () use ($s, $second): void {
        // El actor leyó sus roles antes de que la otra petición le quitase el Titular: en memoria sigue siéndolo.
        $staleActor = User::query()->findOrFail($s['owner']->id)->load('roles');
        $target = User::query()->findOrFail($second->id)->load('roles');
        User::query()->findOrFail($s['owner']->id)->syncRoles([BaseRole::PHARMACIST]);

        expect(fn () => app(UserService::class)->update(
            $target,
            ['name' => $target->name, 'email' => $target->email, 'role' => BaseRole::PHARMACIST],
            [],
            $staleActor,
        ))->toThrow(fn (ApiException $e) => expect($e->errorCode)->toBe(ErrorCode::LastOwner));
    });

    expect(roleOf($second))->toBe(BaseRole::OWNER);
});

it('reactivar exige plaza libre y reenvía la invitación si aún no tiene contraseña', function () {
    $s = lifecycleScenario(['max_users' => 3]);
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['active' => false, 'password_set_at' => null]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$inactive->id}/activate")->assertStatus(422)->assertJsonPath('code', 'PLAN_LIMIT_REACHED');
    Notification::assertNothingSent();

    $s['tenant']->forceFill(['max_users' => 4])->save();
    $this->postJson("/api/users/{$inactive->id}/activate")->assertOk()->assertJsonPath('data.active', true);
    Notification::assertSentTo($inactive, SetPasswordNotification::class);
});

it('reactivar a quien ya tiene contraseña no envía invitación', function () {
    $s = lifecycleScenario();
    $inactive = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['active' => false]);
    Sanctum::actingAs($s['owner']);

    $this->postJson("/api/users/{$inactive->id}/activate")->assertOk()->assertJsonPath('data.active', true);
    Notification::assertNothingSent();
});

it('borrar anonimiza el email, quita rol, farmacias, tokens y enlaces, y deja el email libre para otra cuenta', function () {
    $s = lifecycleScenario();
    $target = $s['pharmacistA'];
    $email = $target->email;
    $target->createToken('web');
    DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'x', 'created_at' => now()]);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$target->id}")->assertNoContent();

    $stored = User::withTrashed()->findOrFail($target->id);
    expect($stored->trashed())->toBeTrue()
        ->and($stored->email)->toBe("deleted+{$target->id}@gesfar.invalid")
        ->and(roleOf($target))->toBeNull()
        ->and(pharmacyIdsOf($target))->toBe([])
        ->and($target->tokens()->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', $email)->count())->toBe(0);
    $this->getJson("/api/users/{$target->id}")->assertNotFound();
    $this->getJson('/api/users')->assertOk()->assertJsonPath('meta.total', 2);
    $this->deleteJson("/api/users/{$s['owner']->id}")->assertStatus(422)
        ->assertJsonPath('message', 'No puedes eliminar tu propio usuario.');

    $other = lifecycleScenario();
    Sanctum::actingAs($other['owner']);
    $this->postJson('/api/users', editUserPayload($target, BaseRole::TECHNICIAN, [], ['email' => $email]))->assertCreated();
});

it('un enlace de alta pendiente deja de servir al borrar al usuario aunque otra cuenta reutilice el email', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['owner']);
    $id = $this->postJson('/api/users', editUserPayload($s['pharmacistA'], BaseRole::TECHNICIAN, [$s['a']->id], ['email' => 'reusado@farmacia.es']))
        ->assertCreated()
        ->json('data.id');
    $token = inviteTokenFor(User::query()->findOrFail($id));

    $this->deleteJson("/api/users/{$id}")->assertNoContent();
    makeTenantUser(makeTenant(), attributes: ['email' => 'reusado@farmacia.es', 'password_set_at' => null]);

    $this->postJson('/api/auth/reset-password', [
        'token' => $token,
        'email' => 'reusado@farmacia.es',
        'password' => 'Clave12345',
        'password_confirmation' => 'Clave12345',
        'type' => 'set',
    ])->assertStatus(422)->assertJsonValidationErrors('token');
});

it('reenvía la invitación como máximo 3 veces por hora y solo a quien no tiene contraseña', function () {
    $s = lifecycleScenario();
    $invited = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['password_set_at' => null]);
    $url = "/api/users/{$invited->id}/resend-invite";

    // Un usuario de otra cuenta recibe 404 y no gasta el cupo.
    Sanctum::actingAs(lifecycleScenario()['owner']);
    foreach (range(1, 3) as $attempt) {
        $this->postJson($url)->assertNotFound();
    }

    Sanctum::actingAs($s['owner']);
    foreach (range(1, 3) as $attempt) {
        $this->postJson($url)->assertOk()->assertJsonPath('data.message', 'Invitación enviada.');
    }
    $this->postJson($url)->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    Notification::assertSentToTimes($invited, SetPasswordNotification::class, 3);

    $this->postJson("/api/users/{$s['pharmacistA']->id}/resend-invite")->assertStatus(422)
        ->assertJsonPath('message', 'Este usuario ya ha creado su contraseña.');
});

it('sin users.update no se edita, desactiva ni reenvía, y sin users.delete no se borra', function () {
    $s = lifecycleScenario();
    Sanctum::actingAs($s['pharmacistA']);
    $id = $s['technicianAB']->id;

    $this->putJson("/api/users/{$id}", editUserPayload($s['technicianAB'], BaseRole::TECHNICIAN, [$s['a']->id]))->assertForbidden();
    $this->postJson("/api/users/{$id}/deactivate")->assertForbidden();
    $this->postJson("/api/users/{$id}/resend-invite")->assertForbidden();
    $this->deleteJson("/api/users/{$id}")->assertForbidden();
});

it('aísla la edición, el borrado y las acciones entre clientes', function () {
    $victim = lifecycleScenario();
    $intruder = lifecycleScenario();
    $target = $victim['pharmacistA'];

    assertTenantIsolation($this, $intruder['owner'], $target->id, [
        'update' => ['/api/users/{id}', editUserPayload($target, BaseRole::TECHNICIAN, [])],
        'post' => ['/api/users/{id}/activate', '/api/users/{id}/deactivate', '/api/users/{id}/resend-invite'],
        'delete' => '/api/users/{id}',
    ]);

    $stored = User::query()->findOrFail($target->id);
    expect($stored->active)->toBeTrue()
        ->and($stored->email)->toBe($target->email)
        ->and(roleOf($target))->toBe(BaseRole::PHARMACIST);
});

it('un gestor sin rol Titular no puede editar, desactivar, borrar ni reenviar la invitación a un Titular visible', function () {
    $s = lifecycleScenario();
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.update', 'users.delete', 'pharmacies.access_all']);
    Sanctum::actingAs($manager);
    $url = "/api/users/{$s['owner']->id}";

    $this->putJson($url, editUserPayload($s['owner'], BaseRole::OWNER, [$s['a']->id], ['email' => 'secuestro@farmacia.es']))->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
    $this->postJson("{$url}/deactivate")->assertForbidden();
    $this->postJson("{$url}/activate")->assertForbidden();
    $this->postJson("{$url}/resend-invite")->assertForbidden();
    $this->deleteJson($url)->assertForbidden();
    $this->getJson($url)->assertOk();

    $stored = User::query()->findOrFail($s['owner']->id);
    expect($stored->email)->toBe($s['owner']->email)->and($stored->active)->toBeTrue()->and($stored->trashed())->toBeFalse();
});

it('un gestor sin rol Titular no reactiva a un Titular desactivado', function () {
    $s = lifecycleScenario();
    $inactiveOwner = makeTenantUser($s['tenant'], role: BaseRole::OWNER, attributes: ['active' => false]);
    Sanctum::actingAs(makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all']));

    $this->postJson("/api/users/{$inactiveOwner->id}/activate")->assertForbidden()
        ->assertJsonPath('message', 'Solo un Titular puede gestionar a otro Titular.');

    expect(User::query()->findOrFail($inactiveOwner->id)->active)->toBeFalse();
});

it('borrar decide con el usuario recargado bajo el bloqueo y no repite el borrado de uno ya borrado', function () {
    $s = lifecycleScenario();
    $stale = User::query()->findOrFail($s['technicianAB']->id);
    // Otra petición le cambió el email después de cargarlo y antes de bloquear.
    User::query()->whereKey($stale->id)->update(['email' => 'nuevo@farmacia.es']);
    DB::table('password_set_tokens')->insert(['email' => 'nuevo@farmacia.es', 'token' => 'x', 'created_at' => now()]);

    inTenant($s['tenant'], fn () => app(UserService::class)->delete($stale, $s['owner']));

    expect(DB::table('password_set_tokens')->where('email', 'nuevo@farmacia.es')->exists())->toBeFalse();

    // Dos borrados del mismo usuario cargado antes de que el primero termine: el segundo no hace nada.
    $first = User::query()->findOrFail($s['pharmacistA']->id);
    $second = User::query()->findOrFail($s['pharmacistA']->id);
    inTenant($s['tenant'], fn () => app(UserService::class)->delete($first, $s['owner']));
    $deletedAt = User::withTrashed()->findOrFail($first->id)->deleted_at;
    $this->travel(1)->hours();
    inTenant($s['tenant'], fn () => app(UserService::class)->delete($second, $s['owner']));

    expect(User::withTrashed()->findOrFail($first->id)->deleted_at?->equalTo($deletedAt))->toBeTrue();
});

it('un Titular sí gestiona a otro Titular, con la regla del último Titular', function () {
    $s = lifecycleScenario();
    $second = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    Sanctum::actingAs($s['owner']);

    $this->putJson("/api/users/{$second->id}", editUserPayload($second, BaseRole::OWNER, [], ['phone' => '655']))->assertOk()
        ->assertJsonPath('data.phone', '655');
    $this->postJson("/api/users/{$second->id}/deactivate")->assertOk()->assertJsonPath('data.active', false);
    $this->postJson("/api/users/{$second->id}/activate")->assertOk()->assertJsonPath('data.active', true);
    $this->deleteJson("/api/users/{$second->id}")->assertNoContent();

    $third = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    Sanctum::actingAs($third);
    $this->postJson("/api/users/{$s['owner']->id}/deactivate")->assertOk();
    $this->putJson("/api/users/{$third->id}", editUserPayload($third, BaseRole::OWNER, []))->assertOk();
});

it('un gestor sin access_all que da de alta el email de un desactivado fuera de su alcance recibe 422 sin el nombre', function () {
    $s = lifecycleScenario();
    $hidden = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['email' => 'oculto@farmacia.es', 'name' => 'Secreto', 'last_name' => 'Oculto', 'active' => false]);
    $hidden->pharmacies()->attach($s['b']->id);
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.create']);
    $manager->pharmacies()->attach($s['a']->id);
    Sanctum::actingAs($manager);

    $response = $this->postJson('/api/users', editUserPayload($hidden, BaseRole::TECHNICIAN, [$s['a']->id], ['email' => 'oculto@farmacia.es']))
        ->assertStatus(422)
        ->assertJsonPath('errors.email.0', UserService::EMAIL_TAKEN);
    expect($response->getContent())->not->toContain('Secreto');

    $visible = makeTenantUser($s['tenant'], role: BaseRole::TECHNICIAN, attributes: ['email' => 'visible@farmacia.es', 'active' => false]);
    $visible->pharmacies()->attach($s['a']->id);
    $this->postJson('/api/users', editUserPayload($visible, BaseRole::TECHNICIAN, [$s['a']->id], ['email' => 'visible@farmacia.es']))
        ->assertStatus(409)->assertJsonPath('code', 'USER_EXISTS_INACTIVE');
});

it('el email de un desactivado de otra cuenta responde 422', function () {
    $s = lifecycleScenario();
    $foreign = makeTenantUser(makeTenant(), attributes: ['email' => 'inactivo@otra.es', 'name' => 'Ajeno', 'active' => false]);
    Sanctum::actingAs($s['owner']);

    $response = $this->postJson('/api/users', editUserPayload($foreign, BaseRole::TECHNICIAN, [], ['email' => 'inactivo@otra.es']))
        ->assertStatus(422)->assertJsonPath('errors.email.0', UserService::EMAIL_TAKEN);
    expect($response->getContent())->not->toContain('Ajeno');
});
