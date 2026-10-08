<?php

declare(strict_types=1);

use App\Notifications\ResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use App\Services\Auth\PasswordLinks;
use App\Support\Permissions\BaseRole;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

function captureToken(object $user, string $notification): string
{
    $token = null;
    Notification::assertSentTo($user, $notification, function ($n) use (&$token) {
        $token = $n->token;

        return true;
    });

    return $token;
}

it('envía el enlace de recuperación y permite cambiar la contraseña una sola vez', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'ana@farmacia.com']);
    $user->createToken('web');

    $this->postJson('/api/auth/forgot-password', ['email' => 'ANA@farmacia.com'])->assertOk();
    $token = captureToken($user, ResetPasswordNotification::class);

    $payload = ['token' => $token, 'email' => 'ana@farmacia.com', 'password' => 'NuevaClave123', 'password_confirmation' => 'NuevaClave123', 'type' => 'reset'];
    $this->postJson('/api/auth/reset-password', $payload)->assertOk();

    expect(Hash::check('NuevaClave123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);

    $this->postJson('/api/auth/reset-password', $payload)->assertStatus(422)->assertJsonValidationErrors('token');
});

it('responde igual si el email no existe y no envía nada', function () {
    $this->postJson('/api/auth/forgot-password', ['email' => 'nadie@farmacia.com'])
        ->assertOk()->assertJsonPath('data.message', 'Si el email está registrado, recibirás un enlace para restablecer la contraseña.');

    Notification::assertNothingSent();
});

it('el enlace de alta permite crear la contraseña y caduca a las 72 horas', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'nuevo@farmacia.com']);
    app(PasswordLinks::class)->sendSetPasswordLink($user);
    $token = captureToken($user, SetPasswordNotification::class);

    $this->travel(71)->hours();
    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'nuevo@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertOk();
});

it('un enlace de alta caducado no sirve', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'nuevo@farmacia.com']);
    app(PasswordLinks::class)->sendSetPasswordLink($user);
    $token = captureToken($user, SetPasswordNotification::class);

    $this->travel(73)->hours();
    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'nuevo@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertStatus(422)->assertJsonValidationErrors('token');
});

it('un token de recuperación no sirve como token de alta', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'ana@farmacia.com']);
    $this->postJson('/api/auth/forgot-password', ['email' => 'ana@farmacia.com']);
    $token = captureToken($user, ResetPasswordNotification::class);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'ana@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertStatus(422)->assertJsonValidationErrors('token');
});

it('exige contraseña de al menos 8 caracteres con letras y números', function () {
    $this->postJson('/api/auth/reset-password', ['token' => 'x', 'email' => 'a@b.com', 'password' => 'corta', 'password_confirmation' => 'corta', 'type' => 'reset'])
        ->assertStatus(422)->assertJsonValidationErrors('password');
});

it('el email de recuperación apunta a la web', function () {
    config(['gesfar.app.front_url' => 'https://app.gesfar.es']);
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'ana@farmacia.com']);

    $mail = (new ResetPasswordNotification('abc'))->toMail($user);

    expect($mail->actionUrl)->toBe('https://app.gesfar.es/reset-password?token=abc&email=ana%40farmacia.com');
});

it('responde 422 si el email llega como array', function () {
    $this->postJson('/api/auth/forgot-password', ['email' => ['x']])
        ->assertStatus(422)->assertJsonValidationErrors('email');
});

it('crear la contraseña desde la invitación marca que el usuario ya la tiene', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER, attributes: ['email' => 'invitado@farmacia.com', 'password_set_at' => null]);
    app(PasswordLinks::class)->sendSetPasswordLink($user);
    $token = captureToken($user, SetPasswordNotification::class);

    $this->postJson('/api/auth/reset-password', ['token' => $token, 'email' => 'invitado@farmacia.com', 'password' => 'Clave12345', 'password_confirmation' => 'Clave12345', 'type' => 'set'])
        ->assertOk();

    expect($user->fresh()->hasPassword())->toBeTrue();
});
