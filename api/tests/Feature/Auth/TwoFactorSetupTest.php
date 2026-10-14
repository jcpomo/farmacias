<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function tfSetupTechnician(): User
{
    return makeTenantUser(makeTenant(), role: BaseRole::TECHNICIAN, attributes: ['email' => 'ana@farmacia.com', 'password' => 'secreto123']);
}

it('genera un secreto sin confirmar con su URI otpauth para el QR', function () {
    config(['app.name' => 'Gesfar']);
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);

    $response = $this->postJson('/api/me/two-factor')->assertOk();
    $secret = $response->json('data.secret');

    expect($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($response->json('data.otpauth_url'))
        ->toBe("otpauth://totp/Gesfar:ana%40farmacia.com?secret={$secret}&issuer=Gesfar&algorithm=SHA1&digits=6&period=30")
        ->and($tech->fresh()->two_factor_secret)->toBe($secret)
        ->and($tech->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('confirmar con el código correcto la activa, devuelve 10 códigos de recuperación y lo audita', function () {
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);
    $secret = $this->postJson('/api/me/two-factor')->json('data.secret');

    $this->postJson('/api/me/two-factor/confirm', ['code' => wrongTotp($secret)])
        ->assertStatus(422)->assertJsonValidationErrors('code');
    expect($tech->fresh()->hasTwoFactorEnabled())->toBeFalse();

    $response = $this->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk();
    $codes = $response->json('data.recovery_codes');
    $fresh = $tech->fresh();

    expect($codes)->toHaveCount(10)
        ->and($response->json('data.token'))->toBeNull()
        ->and($fresh->hasTwoFactorEnabled())->toBeTrue()
        ->and(Hash::check($codes[0], $fresh->two_factor_recovery_codes[0]))->toBeTrue();

    $log = auditEntries($tech->tenant, 'user.two_factor_enabled');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBe($tech->id)
        ->and($log[0]->subject_id)->toBe($tech->id);
});

it('confirmar sin secreto o con la verificación ya activa responde 422 INVALID_TRANSITION', function () {
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);

    $this->postJson('/api/me/two-factor/confirm', ['code' => '123456'])
        ->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');

    enableTwoFactor($tech);

    $this->postJson('/api/me/two-factor')->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->postJson('/api/me/two-factor/confirm', ['code' => '123456'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('regenerar los códigos pide la contraseña y anula los anteriores', function () {
    $tech = tfSetupTechnician();
    ['recovery_codes' => $old] = enableTwoFactor($tech);
    Sanctum::actingAs($tech);

    $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'mala'])
        ->assertStatus(422)->assertJsonValidationErrors(['password' => 'La contraseña no es correcta.']);

    $new = $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'secreto123'])->assertOk()->json('data.recovery_codes');
    $auth = app(TwoFactorAuthenticator::class);

    expect($new)->toHaveCount(10)
        ->and($auth->useRecoveryCode($tech->fresh(), $old[0]))->toBeFalse()
        ->and($auth->useRecoveryCode($tech->fresh(), $new[0]))->toBeTrue();
});

it('desactivarla pide la contraseña, la borra y lo audita', function () {
    $tech = tfSetupTechnician();
    enableTwoFactor($tech);
    Sanctum::actingAs($tech);

    $this->deleteJson('/api/me/two-factor', ['password' => 'mala'])->assertStatus(422)->assertJsonValidationErrors('password');
    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])->assertNoContent();

    expect($tech->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($tech->fresh()->two_factor_secret)->toBeNull()
        ->and(auditEntries($tech->tenant, 'user.two_factor_disabled'))->toHaveCount(1);
});

it('no se puede desactivar si es obligatoria para el rol', function () {
    enforceTwoFactor();
    $owner = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['password' => 'secreto123']);
    enableTwoFactor($owner);
    Sanctum::actingAs($owner);

    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])
        ->assertStatus(403)
        ->assertExactJson(['message' => 'La verificación en dos pasos es obligatoria para tu rol.', 'code' => 'FORBIDDEN']);

    expect($owner->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('sin la verificación activa, regenerar o desactivar responde 422 INVALID_TRANSITION', function () {
    Sanctum::actingAs(tfSetupTechnician());

    $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'secreto123'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])->assertStatus(422)->assertJsonPath('code', 'INVALID_TRANSITION');
});

it('el Super-administrador también la configura, sin auditoría porque no tiene cliente', function () {
    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);

    $secret = $this->postJson('/api/me/two-factor')->assertOk()->json('data.secret');
    $this->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk();

    expect($admin->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('un usuario desactivado recibe 403 USER_DISABLED', function () {
    $tech = tfSetupTechnician();
    $tech->forceFill(['active' => false])->save();
    Sanctum::actingAs($tech);

    $this->postJson('/api/me/two-factor')->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
});

it('confirmar con el token de configuración lo sustituye por uno completo con el mismo nombre', function () {
    $owner = makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    $setup = $owner->createToken('movil', [TwoFactorPolicy::SETUP_ABILITY])->plainTextToken;

    $secret = $this->withToken($setup)->postJson('/api/me/two-factor')->assertOk()->json('data.secret');
    $full = $this->withToken($setup)->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk()->json('data.token');

    $token = $owner->tokens()->sole();
    expect($full)->toBeString()
        ->and($token->abilities)->toBe(['*'])
        ->and($token->name)->toBe('movil');
});

it('la sesión dice si la verificación está activa y si es obligatoria', function () {
    enforceTwoFactor();
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER);
    $tech = makeTenantUser($tenant, role: BaseRole::TECHNICIAN);

    Sanctum::actingAs($owner);
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => true]);

    Sanctum::actingAs($tech);
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => false]);

    enableTwoFactor($tech);
    Sanctum::actingAs($tech->fresh());
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => true, 'required' => false]);

    Sanctum::actingAs(User::factory()->superadmin()->create());
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => true]);
});

it('limita la gestión a 10 peticiones por minuto por usuario', function () {
    Sanctum::actingAs(tfSetupTechnician());

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/me/two-factor')->assertOk();
    }

    $this->postJson('/api/me/two-factor')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('el servicio se niega a reiniciar o reconfirmar una verificación ya activa', function () {
    $tech = tfSetupTechnician();
    $auth = app(TwoFactorAuthenticator::class);
    ['secret' => $secret] = enableTwoFactor($tech);

    expect(fn () => $auth->startSetup($tech->fresh()))->toThrow(ApiException::class)
        ->and(fn () => $auth->confirm($tech->fresh(), totp($secret)))->toThrow(ApiException::class)
        ->and($tech->fresh()->two_factor_secret)->toBe($secret)
        ->and($tech->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

it('required no falla si el permiso roles.manage no está sincronizado', function () {
    $tech = tfSetupTechnician();
    Permission::query()->where('name', 'roles.manage')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(TwoFactorPolicy::required($tech->fresh()))->toBeFalse();
});

it('los códigos del autenticador son parámetros sensibles', function () {
    foreach (['verifyCode' => 'code', 'useRecoveryCode' => 'code', 'confirm' => 'code'] as $method => $param) {
        $parameter = collect((new ReflectionMethod(TwoFactorAuthenticator::class, $method))->getParameters())
            ->first(fn (ReflectionParameter $p) => $p->getName() === $param);

        expect($parameter->getAttributes(SensitiveParameter::class))->toHaveCount(1, "{$method}()");
    }
});

it('confirmar y regenerar releen al usuario con bloqueo dentro de una transacción', function () {
    $tech = tfSetupTechnician();
    Sanctum::actingAs($tech);
    $secret = $this->postJson('/api/me/two-factor')->json('data.secret');

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains(strtolower($query->sql), 'for update') && str_contains($query->sql, '`users`')) {
            $queries[] = $query->sql;
        }
    });

    $this->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk();
    expect($queries)->toHaveCount(1);

    $this->postJson('/api/me/two-factor/recovery-codes', ['password' => 'secreto123'])->assertOk();
    expect($queries)->toHaveCount(2);
});

it('por defecto no es obligatoria para nadie: el Titular y el Super-administrador entran con token completo y pueden desactivarla', function () {
    $tenant = makeTenant();
    $owner = makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['password' => 'secreto123']);
    $admin = User::factory()->superadmin()->create();

    expect(TwoFactorPolicy::required($owner))->toBeFalse()
        ->and(TwoFactorPolicy::required($admin))->toBeFalse();

    Sanctum::actingAs($owner, ['*']);
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => false]);

    enableTwoFactor($owner);
    $this->deleteJson('/api/me/two-factor', ['password' => 'secreto123'])->assertNoContent();
    expect($owner->fresh()->hasTwoFactorEnabled())->toBeFalse();
});
