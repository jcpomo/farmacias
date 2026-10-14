<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorChallenges;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('el Titular restablece la verificación de un técnico: la borra, cierra sus sesiones y retos y lo audita', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    $s['technician']->createToken('web');
    app(TwoFactorChallenges::class)->create($s['technician'], 'web');
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['technician']->id}/two-factor")->assertNoContent();

    $tech = $s['technician']->fresh();
    expect($tech->hasTwoFactorEnabled())->toBeFalse()
        ->and($tech->two_factor_secret)->toBeNull()
        ->and($tech->two_factor_recovery_codes)->toBeNull()
        ->and($tech->tokens()->count())->toBe(0)
        ->and(DB::table('two_factor_challenges')->count())->toBe(0);

    $log = auditEntries($s['tenant'], 'user.two_factor_reset');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBe($s['owner']->id)
        ->and($log[0]->subject_id)->toBe($s['technician']->id);
});

it('un Titular restablece la de otro Titular', function () {
    $s = incidentScenario();
    $other = makeTenantUser($s['tenant'], role: BaseRole::OWNER);
    enableTwoFactor($other);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$other->id}/two-factor")->assertNoContent();

    expect($other->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('solo un Titular puede restablecerla', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    $manager = makeTenantUser($s['tenant'], ['users.view', 'users.update', 'pharmacies.access_all'], BaseRole::PHARMACIST);
    Sanctum::actingAs($manager);

    $this->deleteJson("/api/users/{$s['technician']->id}/two-factor")
        ->assertStatus(403)
        ->assertExactJson(['message' => 'Solo un Titular puede restablecer la verificación en dos pasos.', 'code' => 'FORBIDDEN']);

    expect($s['technician']->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('la propia se gestiona desde el perfil', function () {
    $s = incidentScenario();
    enableTwoFactor($s['owner']);
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['owner']->id}/two-factor")
        ->assertStatus(403)
        ->assertJsonPath('message', 'Tu propia verificación en dos pasos se gestiona desde tu perfil.');
});

it('un usuario sin verificación activa responde 422 INVALID_TRANSITION', function () {
    $s = incidentScenario();
    Sanctum::actingAs($s['owner']);

    $this->deleteJson("/api/users/{$s['technician']->id}/two-factor")->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('un Titular de otro cliente recibe 404', function () {
    $victim = incidentScenario();
    enableTwoFactor($victim['technician']);
    $intruder = makeTenantUser(makeTenant(), role: BaseRole::OWNER);

    assertTenantIsolation($this, $intruder, $victim['technician']->id, ['delete' => '/api/users/{id}/two-factor']);

    expect($victim['technician']->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('la ficha y el listado de usuarios dicen si tiene la verificación activada', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    Sanctum::actingAs($s['owner']);

    $this->getJson("/api/users/{$s['technician']->id}")->assertOk()->assertJsonPath('data.two_factor_enabled', true);
    $this->getJson("/api/users/{$s['pharmacist']->id}")->assertOk()->assertJsonPath('data.two_factor_enabled', false);

    $listed = collect($this->getJson('/api/users')->assertOk()->json('data'))->firstWhere('id', $s['technician']->id);
    expect($listed['two_factor_enabled'])->toBeTrue();
});

it('gesfar:reset-two-factor la restablece por email, cierra sesiones y audita con autor Sistema', function () {
    $s = incidentScenario();
    enableTwoFactor($s['technician']);
    $s['technician']->createToken('web');

    $this->artisan('gesfar:reset-two-factor', ['email' => '  '.strtoupper($s['technician']->email).' '])
        ->expectsOutputToContain('restablecida')
        ->assertSuccessful();

    $log = auditEntries($s['tenant'], 'user.two_factor_reset');
    expect($s['technician']->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($s['technician']->tokens()->count())->toBe(0)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBeNull()
        ->and($log[0]->actor_name)->toBe('Sistema');
});

it('gesfar:reset-two-factor sirve para el Super-administrador y falla con un email desconocido', function () {
    $admin = User::factory()->superadmin()->create(['email' => 'admin@gesfar.es']);
    enableTwoFactor($admin);

    $this->artisan('gesfar:reset-two-factor', ['email' => 'admin@gesfar.es'])->assertSuccessful();
    $this->artisan('gesfar:reset-two-factor', ['email' => 'nadie@gesfar.es'])
        ->expectsOutputToContain('No existe ningún usuario')
        ->assertFailed();

    expect($admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('gesfar:reset-two-factor avisa y no audita si el usuario no tiene verificación activa', function () {
    $s = incidentScenario();

    $this->artisan('gesfar:reset-two-factor', ['email' => $s['technician']->email])
        ->expectsOutputToContain('no tiene activada')
        ->assertSuccessful();

    expect(auditEntries($s['tenant'], 'user.two_factor_reset'))->toBeEmpty();
});
