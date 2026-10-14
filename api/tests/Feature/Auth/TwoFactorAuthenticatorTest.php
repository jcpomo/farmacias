<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticator;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

it('guarda el secreto cifrado y los códigos como hashes, fuera de $fillable y de toArray', function () {
    $user = makeTenantUser(makeTenant());
    ['secret' => $secret, 'recovery_codes' => $codes] = enableTwoFactor($user);

    $row = DB::table('users')->where('id', $user->id)->first();
    $stored = json_decode((string) $row->two_factor_recovery_codes, true);
    $fresh = $user->fresh();

    expect($row->two_factor_secret)->not->toBe($secret)
        ->and($fresh->two_factor_secret)->toBe($secret)
        ->and($stored)->toHaveCount(10)
        ->and((string) $row->two_factor_recovery_codes)->not->toContain($codes[0])
        ->and(Hash::check($codes[0], $stored[0]))->toBeTrue()
        ->and($fresh->hasTwoFactorEnabled())->toBeTrue()
        ->and(array_intersect(
            ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_timestep'],
            $fresh->getFillable(),
        ))->toBe([])
        ->and($fresh->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep']);
});

it('acepta el código actual (también con espacios) una sola vez y rechaza uno incorrecto o con letras', function () {
    $user = makeTenantUser(makeTenant());
    ['secret' => $secret] = enableTwoFactor($user);
    $auth = app(TwoFactorAuthenticator::class);
    $code = totp($secret);

    expect($auth->verifyCode($user, wrongTotp($secret)))->toBeFalse()
        ->and($auth->verifyCode($user, 'abcdef'))->toBeFalse()
        ->and($auth->verifyCode($user, substr($code, 0, 3).' '.substr($code, 3)))->toBeTrue()
        ->and($user->fresh()->two_factor_last_timestep)->toBeInt()
        ->and($auth->verifyCode($user->fresh(), $code))->toBeFalse();
});

it('sin secreto ningún código vale', function () {
    $user = makeTenantUser(makeTenant());

    expect(app(TwoFactorAuthenticator::class)->verifyCode($user, '123456'))->toBeFalse();
});

it('genera 10 códigos de recuperación distintos de 10 caracteres sin I, O, 0 ni 1', function () {
    $codes = app(TwoFactorAuthenticator::class)->generateRecoveryCodes();

    expect($codes)->toHaveCount(10)
        ->and(array_unique($codes))->toHaveCount(10)
        ->and(array_is_list($codes))->toBeTrue();

    foreach ($codes as $code) {
        expect($code)->toMatch('/^[A-HJ-NP-Z2-9]{10}$/');
    }
});

it('un código de recuperación sirve una sola vez, también en minúsculas o con guion', function () {
    $user = makeTenantUser(makeTenant());
    ['recovery_codes' => $codes] = enableTwoFactor($user);
    $auth = app(TwoFactorAuthenticator::class);
    $typed = strtolower(substr($codes[0], 0, 5).'-'.substr($codes[0], 5));

    expect($auth->useRecoveryCode($user, 'NOEXISTE00'))->toBeFalse()
        ->and($auth->useRecoveryCode($user, 'corto'))->toBeFalse()
        ->and($auth->useRecoveryCode($user, $typed))->toBeTrue()
        ->and($user->fresh()->two_factor_recovery_codes)->toHaveCount(9)
        ->and($auth->useRecoveryCode($user->fresh(), $codes[0]))->toBeFalse()
        ->and($auth->useRecoveryCode($user->fresh(), $codes[1]))->toBeTrue();
});

it('startSetup deja un secreto sin confirmar y confirm lo activa solo con un código correcto', function () {
    $user = makeTenantUser(makeTenant());
    $auth = app(TwoFactorAuthenticator::class);

    $secret = $auth->startSetup($user);

    expect($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($user->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($auth->confirm($user, wrongTotp($secret)))->toBeNull()
        ->and($user->fresh()->hasTwoFactorEnabled())->toBeFalse();

    $codes = $auth->confirm($user, totp($secret));

    expect($codes)->toHaveCount(10)
        ->and($user->fresh()->hasTwoFactorEnabled())->toBeTrue()
        ->and($user->fresh()->two_factor_confirmed_at)->not->toBeNull();
});

it('regenerar sustituye los códigos y desactivar o restablecer lo borra todo', function () {
    $user = makeTenantUser(makeTenant());
    ['recovery_codes' => $old] = enableTwoFactor($user);
    $user->createToken('web');
    $auth = app(TwoFactorAuthenticator::class);

    $new = $auth->regenerateRecoveryCodes($user);

    expect($auth->useRecoveryCode($user->fresh(), $old[0]))->toBeFalse()
        ->and($auth->useRecoveryCode($user->fresh(), $new[0]))->toBeTrue();

    $auth->disable($user);
    $fresh = $user->fresh();

    expect($fresh->hasTwoFactorEnabled())->toBeFalse()
        ->and($fresh->two_factor_secret)->toBeNull()
        ->and($fresh->two_factor_recovery_codes)->toBeNull()
        ->and($fresh->two_factor_confirmed_at)->toBeNull()
        ->and($fresh->two_factor_last_timestep)->toBeNull()
        ->and($fresh->tokens()->count())->toBe(1);

    enableTwoFactor($fresh);
    $auth->reset($fresh);

    expect($fresh->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($fresh->tokens()->count())->toBe(0);
});

it('es obligatoria para el Super-administrador, el Titular y quien tiene roles.manage', function () {
    enforceTwoFactor();
    $tenant = makeTenant();

    expect(TwoFactorPolicy::required(User::factory()->superadmin()->create()))->toBeTrue()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, role: BaseRole::OWNER)))->toBeTrue()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, ['roles.manage'], BaseRole::TECHNICIAN)))->toBeTrue()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, role: BaseRole::PHARMACIST)))->toBeFalse()
        ->and(TwoFactorPolicy::required(makeTenantUser($tenant, role: BaseRole::TECHNICIAN)))->toBeFalse()
        ->and(app(TenantContext::class)->has())->toBeFalse();
});

it('reconoce el token de solo configuración y no confunde un token completo', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER);

    $setup = $user->createToken('web', [TwoFactorPolicy::SETUP_ABILITY])->accessToken;
    $full = $user->createToken('web')->accessToken;

    expect(TwoFactorPolicy::hasSetupOnlyToken($user->withAccessToken($setup)))->toBeTrue()
        ->and(TwoFactorPolicy::hasSetupOnlyToken($user->withAccessToken($full)))->toBeFalse();
});
