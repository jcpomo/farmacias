<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function tfOwner(): User
{
    $tenant = makeTenant(['name' => 'Farmacia Centro']);

    return makeTenantUser($tenant, role: BaseRole::OWNER, attributes: ['email' => 'owner@farmacia.com', 'password' => 'secreto123']);
}

function tfLogin(string $email = 'owner@farmacia.com'): TestResponse
{
    return test()->postJson('/api/auth/login', ['email' => $email, 'password' => 'secreto123']);
}

/**
 * @param  array<string, mixed>  $body
 */
function tfChallenge(array $body): TestResponse
{
    return test()->postJson('/api/auth/two-factor', $body);
}

it('con la verificación activada, la contraseña correcta devuelve un reto y no un token', function () {
    $owner = tfOwner();
    enableTwoFactor($owner);

    $response = tfLogin()->assertOk()->assertJsonPath('data.two_factor', true);
    $challenge = $response->json('data.challenge');

    expect(array_keys($response->json('data')))->toBe(['two_factor', 'challenge'])
        ->and(strlen($challenge))->toBe(64)
        ->and($owner->tokens()->count())->toBe(0)
        ->and($owner->fresh()->last_login_at)->toBeNull()
        ->and(auditEntries($owner->tenant, 'auth.login'))->toBe([])
        ->and(DB::table('two_factor_challenges')->where('user_id', $owner->id)->value('token_hash'))->toBe(hash('sha256', $challenge));
});

it('el código de la app completa el inicio de sesión con token completo, sesión y auditoría', function () {
    enforceTwoFactor();
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);

    $response = tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => totp($secret)])
        ->assertOk()
        ->assertJsonPath('data.user.id', $owner->id)
        ->assertJsonPath('data.tenant.name', 'Farmacia Centro')
        ->assertJsonPath('data.two_factor', ['enabled' => true, 'required' => true]);

    $token = $owner->tokens()->sole();
    expect($token->abilities)->toBe(['*'])
        ->and($token->name)->toBe('web')
        ->and($owner->fresh()->last_login_at)->not->toBeNull()
        ->and(auditEntries($owner->tenant, 'auth.login'))->toHaveCount(1)
        ->and(DB::table('two_factor_challenges')->count())->toBe(0);

    $this->withToken($response->json('data.token'))->getJson('/api/account')->assertOk();
});

it('conserva el nombre del dispositivo del login', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = $this->postJson('/api/auth/login', ['email' => 'owner@farmacia.com', 'password' => 'secreto123', 'device_name' => 'iPhone de Olga'])
        ->json('data.challenge');

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertOk();

    expect($owner->tokens()->sole()->name)->toBe('iPhone de Olga');
});

it('un código de recuperación sirve una sola vez', function () {
    $owner = tfOwner();
    ['recovery_codes' => $codes] = enableTwoFactor($owner);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'recovery_code' => strtolower($codes[0])])->assertOk();

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'recovery_code' => $codes[0]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['recovery_code' => 'El código de recuperación no es correcto o ya se ha usado.']);

    expect($owner->fresh()->two_factor_recovery_codes)->toHaveCount(9)
        ->and($owner->tokens()->count())->toBe(1);
});

it('el mismo código de la app no sirve en dos inicios de sesión', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $code = totp($secret);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => $code])->assertOk();
    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => $code])
        ->assertStatus(422)->assertJsonValidationErrors(['code' => 'El código no es correcto.']);

    expect($owner->tokens()->count())->toBe(1);
});

it('un código incorrecto responde 422, se audita sin autor y no emite token', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => wrongTotp($secret)])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors(['code' => 'El código no es correcto.']);

    $log = auditEntries($owner->tenant, 'auth.two_factor_failed');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBeNull()
        ->and($log[0]->actor_name)->toBe('Desconocido')
        ->and($log[0]->subject_id)->toBe($owner->id)
        ->and($owner->tokens()->count())->toBe(0);
});

it('tras 5 códigos incorrectos el reto deja de valer', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');

    for ($i = 0; $i < 5; $i++) {
        tfChallenge(['challenge' => $challenge, 'code' => wrongTotp($secret)])->assertStatus(422);
    }

    $this->travel(61)->seconds();

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])
        ->assertStatus(401)->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    expect($owner->tokens()->count())->toBe(0);
});

it('el reto caduca a los 5 minutos y no se puede usar dos veces', function () {
    $owner = tfOwner();
    ['secret' => $secret, 'recovery_codes' => $codes] = enableTwoFactor($owner);

    $old = tfLogin()->json('data.challenge');
    $this->travel(6)->minutes();
    tfChallenge(['challenge' => $old, 'code' => totp($secret)])
        ->assertStatus(401)
        ->assertExactJson(['message' => 'La verificación ha caducado. Vuelve a iniciar sesión.', 'code' => 'TWO_FACTOR_CHALLENGE_EXPIRED']);

    $challenge = tfLogin()->json('data.challenge');
    tfChallenge(['challenge' => $challenge, 'recovery_code' => $codes[0]])->assertOk();
    tfChallenge(['challenge' => $challenge, 'recovery_code' => $codes[1]])->assertStatus(401)->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
});

it('un reto inventado responde 401 y un cuerpo incompleto o con tipos raros 422', function () {
    tfOwner();

    tfChallenge(['challenge' => Str::random(64), 'code' => '123456'])->assertStatus(401)->assertJsonPath('code', 'TWO_FACTOR_CHALLENGE_EXPIRED');
    tfChallenge(['challenge' => ['x']])->assertStatus(422)->assertJsonValidationErrors(['challenge', 'code', 'recovery_code']);
});

it('un nuevo login anula el reto anterior', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $first = tfLogin()->json('data.challenge');
    tfLogin();

    tfChallenge(['challenge' => $first, 'code' => totp($secret)])->assertStatus(401);
});

it('si desactivan al usuario entre el reto y el código responde 403 USER_DISABLED', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');
    $owner->forceFill(['active' => false])->save();

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertStatus(403)->assertJsonPath('code', 'USER_DISABLED');
    expect($owner->tokens()->count())->toBe(0);
});

it('limita a 5 intentos por minuto', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');

    for ($i = 0; $i < 5; $i++) {
        tfChallenge(['challenge' => $challenge, 'code' => wrongTotp($secret)]);
    }

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('el Titular sin verificación recibe un token que solo sirve para configurarla', function () {
    enforceTwoFactor();
    $owner = tfOwner();

    $token = tfLogin()->assertOk()
        ->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => true])
        ->json('data.token');

    expect($owner->tokens()->sole()->abilities)->toBe([TwoFactorPolicy::SETUP_ABILITY]);

    $this->withToken($token)->getJson('/api/account')
        ->assertStatus(403)
        ->assertExactJson(['message' => 'Activa la verificación en dos pasos para continuar.', 'code' => 'TWO_FACTOR_REQUIRED']);
    $this->withToken($token)->getJson('/api/notifications')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    $this->withToken($token)->getJson('/api/billing')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $owner->id);
    $this->withToken($token)->postJson('/api/me/two-factor')->assertOk();
    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
});

it('tras confirmar con el token de configuración, el nuevo token abre la aplicación y el viejo ya no existe', function () {
    enforceTwoFactor();
    $owner = tfOwner();
    $setup = tfLogin()->json('data.token');

    $secret = $this->withToken($setup)->postJson('/api/me/two-factor')->json('data.secret');
    $full = $this->withToken($setup)->postJson('/api/me/two-factor/confirm', ['code' => totp($secret)])->assertOk()->json('data.token');

    app('auth')->forgetGuards();
    $this->withToken($full)->getJson('/api/account')->assertOk();

    app('auth')->forgetGuards();
    $this->withToken($setup)->getJson('/api/auth/me')->assertStatus(401);
    expect($owner->tokens()->sole()->abilities)->toBe(['*']);
});

it('un técnico sin verificación recibe un token completo', function () {
    $tenant = makeTenant();
    $tech = makeTenantUser($tenant, role: BaseRole::TECHNICIAN, attributes: ['email' => 'tec@farmacia.com', 'password' => 'secreto123']);

    $token = tfLogin('tec@farmacia.com')->assertOk()->assertJsonPath('data.two_factor', ['enabled' => false, 'required' => false])->json('data.token');

    expect($tech->tokens()->sole()->abilities)->toBe(['*']);
    $this->withToken($token)->getJson('/api/account')->assertOk();
});

it('el Super-administrador sin verificación no entra en la plataforma hasta configurarla', function () {
    enforceTwoFactor();
    User::factory()->superadmin()->create(['email' => 'admin@gesfar.es', 'password' => 'secreto123']);

    $token = tfLogin('admin@gesfar.es')->assertOk()->assertJsonPath('data.two_factor.required', true)->json('data.token');

    $this->withToken($token)->getJson('/api/platform/tenants')->assertStatus(403)->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
});

it('limita los códigos fallidos por usuario entre retos: tras 10 en 15 minutos ni el código bueno sirve', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);

    // Dos retos agotados con 5 fallos cada uno (el limitador por minuto se salva esperando 61 s).
    foreach ([1, 2] as $_) {
        $challenge = tfLogin()->json('data.challenge');

        for ($i = 0; $i < 5; $i++) {
            tfChallenge(['challenge' => $challenge, 'code' => wrongTotp($secret)])->assertStatus(422);
        }

        $this->travel(61)->seconds();
    }

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => totp($secret)])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    expect($owner->tokens()->count())->toBe(0);

    // Pasados los 15 minutos vuelve a funcionar.
    $this->travel(16)->minutes();
    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => totp($secret)])->assertOk();
});

it('un segundo paso con el cliente suspendido responde 403 y no gasta el código de recuperación', function () {
    $owner = tfOwner();
    ['recovery_codes' => $codes] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');
    $owner->tenant->forceFill(['status' => 'suspended'])->save();

    tfChallenge(['challenge' => $challenge, 'recovery_code' => $codes[0]])->assertStatus(403)->assertJsonPath('code', 'TENANT_SUSPENDED');

    expect($owner->fresh()->two_factor_recovery_codes)->toHaveCount(10)
        ->and($owner->tokens()->count())->toBe(0);
});

it('un usuario desactivado no gasta el código TOTP en el segundo paso', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);
    $challenge = tfLogin()->json('data.challenge');
    $owner->forceFill(['active' => false])->save();

    tfChallenge(['challenge' => $challenge, 'code' => totp($secret)])->assertStatus(403);

    expect($owner->fresh()->two_factor_last_timestep)->toBeNull();
});

it('enviar code y recovery_code a la vez responde 422', function () {
    $owner = tfOwner();
    ['secret' => $secret, 'recovery_codes' => $codes] = enableTwoFactor($owner);

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => totp($secret), 'recovery_code' => $codes[0]])
        ->assertStatus(422)->assertJsonValidationErrors(['code', 'recovery_code']);

    expect($owner->fresh()->two_factor_recovery_codes)->toHaveCount(10)
        ->and($owner->tokens()->count())->toBe(0);
});

it('el bloqueo por usuario se audita como auth.two_factor_failed', function () {
    $owner = tfOwner();
    ['secret' => $secret] = enableTwoFactor($owner);

    foreach ([1, 2] as $_) {
        $challenge = tfLogin()->json('data.challenge');

        for ($i = 0; $i < 5; $i++) {
            tfChallenge(['challenge' => $challenge, 'code' => wrongTotp($secret)]);
        }

        $this->travel(61)->seconds();
    }

    tfChallenge(['challenge' => tfLogin()->json('data.challenge'), 'code' => totp($secret)])->assertStatus(429);

    expect(auditEntries($owner->tenant, 'auth.two_factor_failed'))->toHaveCount(11);
});

it('crear un reto bloquea al usuario antes de tocar los retos', function () {
    $owner = tfOwner();
    enableTwoFactor($owner);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    tfLogin()->assertOk();

    $userLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `users`') && str_contains($sql, 'for update'));
    $delete = collect($queries)->search(fn (string $sql): bool => str_starts_with($sql, 'delete from `two_factor_challenges`'));

    expect($userLock)->not->toBeFalse()
        ->and($delete)->not->toBeFalse()
        ->and($userLock)->toBeLessThan($delete);
});
