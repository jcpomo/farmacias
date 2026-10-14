<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;

/**
 * @return array{0: Tenant, 1: User}
 */
function auditLoginOwner(): array
{
    $tenant = makeTenant(['name' => 'Farmacia Centro']);
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: [
        'name' => 'Olga', 'last_name' => 'Pérez', 'email' => 'owner@farmacia.com', 'password' => 'secreto123',
    ]);

    return [$tenant, $owner];
}

it('un login correcto registra auth.login con el usuario como autor y ficha', function () {
    [$tenant, $owner] = auditLoginOwner();

    $this->postJson('/api/auth/login', ['email' => '  OWNER@Farmacia.com ', 'password' => 'secreto123'])->assertOk();

    $logs = auditEntries($tenant);

    expect($logs)->toHaveCount(1)
        ->and([$logs[0]->event, $logs[0]->actor_id, $logs[0]->actor_name, $logs[0]->subject_type, $logs[0]->subject_id, $logs[0]->subject_label, $logs[0]->ip])
        ->toBe(['auth.login', $owner->id, 'Olga Pérez', 'auth', $owner->id, 'Olga Pérez', '127.0.0.1']);
});

it('una contraseña incorrecta registra auth.login_failed sin autor y la respuesta no cambia', function () {
    [$tenant, $owner] = auditLoginOwner();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'mala'])
        ->assertStatus(401)->assertExactJson(['message' => 'Email o contraseña incorrectos.', 'code' => 'INVALID_CREDENTIALS']);

    $logs = auditEntries($tenant);

    expect($logs)->toHaveCount(1)
        ->and([$logs[0]->event, $logs[0]->actor_id, $logs[0]->actor_name, $logs[0]->subject_id, $logs[0]->changes])
        ->toBe(['auth.login_failed', null, 'Desconocido', $owner->id, null])
        ->and((string) json_encode($logs[0]->toArray()))->not->toContain('mala');
});

it('una cuenta desactivada o un cliente suspendido registran el fallo y conservan su 403', function () {
    [$tenant, $owner] = auditLoginOwner();
    $owner->forceFill(['active' => false])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');

    $owner->forceFill(['active' => true])->save();
    $tenant->forceFill(['status' => 'suspended'])->save();

    $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123'])
        ->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');

    expect(array_map(fn ($log): string => $log->event, auditEntries($tenant)))->toBe(['auth.login_failed', 'auth.login_failed']);
});

it('un email inexistente, un Super-administrador o un usuario borrado no registran nada', function () {
    [$tenant] = auditLoginOwner();
    User::factory()->superadmin()->create(['email' => 'admin@gesfar.es', 'password' => 'secreto123']);
    $gone = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['email' => 'gone@farmacia.com', 'password' => 'secreto123']);
    inTenant($tenant, fn () => $gone->delete());

    $this->postJson('/api/auth/login', ['email' => 'nadie@farmacia.com', 'password' => 'mala'])->assertStatus(401);
    $this->postJson('/api/auth/login', ['email' => 'admin@gesfar.es', 'password' => 'mala'])->assertStatus(401);
    $this->postJson('/api/auth/login', ['email' => 'admin@gesfar.es', 'password' => 'secreto123'])->assertOk();
    $this->postJson('/api/auth/login', ['email' => 'gone@farmacia.com', 'password' => 'secreto123'])->assertStatus(401);

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('restablecer o crear la contraseña desde un enlace registra user.password_changed', function () {
    [$tenant, $owner] = auditLoginOwner();
    $reset = Password::broker('users')->createToken($owner);

    $this->postJson('/api/auth/reset-password', [
        'token' => $reset, 'email' => 'owner@farmacia.com', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123', 'type' => 'reset',
    ])->assertOk();

    $invited = makeTenantUser($tenant, role: BaseRole::PHARMACIST, attributes: ['name' => 'Luis', 'last_name' => 'Gil', 'email' => 'luis@farmacia.com', 'password_set_at' => null]);
    $set = Password::broker('new_users')->createToken($invited);

    $this->postJson('/api/auth/reset-password', [
        'token' => $set, 'email' => 'luis@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set',
    ])->assertOk();

    $logs = auditEntries($tenant, 'user.password_changed');

    expect(array_map(fn ($log): array => [$log->actor_id, $log->subject_id, $log->subject_label, $log->changes], $logs))->toBe([
        [$owner->id, $owner->id, 'Olga Pérez', null],
        [$invited->id, $invited->id, 'Luis Gil', null],
    ]);
});

it('cambiar la contraseña en el perfil registra user.password_changed', function () {
    [$tenant, $owner] = auditLoginOwner();
    Sanctum::actingAs($owner);

    $this->putJson('/api/me/password', ['current_password' => 'secreto123', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123'])
        ->assertOk();

    $logs = auditEntries($tenant);

    expect(array_map(fn ($log): array => [$log->event, $log->actor_id, $log->subject_id, $log->changes], $logs))
        ->toBe([['user.password_changed', $owner->id, $owner->id, null]]);
});
