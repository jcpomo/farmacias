<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Captcha\CaptchaUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeCaptchaVerifier;

/**
 * @return array<string, mixed>
 */
function captchaSignupBody(): array
{
    return [
        'plan' => ['pharmacies' => 1, 'centers' => 1, 'users' => 2],
        'tenant' => ['name' => 'Farmacia Luna', 'cif' => 'B22222222'],
        'pharmacy' => ['name' => 'Farmacia Luna Centro'],
        'owner' => ['name' => 'Eva', 'last_name' => 'Luna', 'email' => 'eva@farmacialuna.es'],
        'accept_terms' => true,
        'accept_privacy' => true,
        'captcha_token' => 'captcha-ok',
    ];
}

/**
 * @return array<string, mixed>
 */
function captchaDemoBody(): array
{
    return [
        'contact_name' => 'Lucía Pérez',
        'pharmacy_name' => 'Farmacia Pérez',
        'email' => 'lucia@farmaciaperez.es',
        'phone' => '600111222',
        'privacy_accepted' => true,
        'captcha_token' => 'captcha-ok',
    ];
}

function captchaStoredRows(): int
{
    return DB::table('demo_requests')->count() + DB::table('tenants')->count();
}

dataset('formularios públicos con captcha', [
    'alta' => ['/api/public/signup', fn (): array => captchaSignupBody()],
    'solicitud de demostración' => ['/api/public/demo-requests', fn (): array => captchaDemoBody()],
]);

beforeEach(fn () => Notification::fake());

it('sin captcha_token responde 422 y no consulta a Cloudflare', function (string $url, array $body) {
    unset($body['captcha_token']);

    $this->postJson($url, $body)->assertStatus(422)
        ->assertJsonValidationErrors(['captcha_token' => 'Completa la comprobación de seguridad.']);

    expect(captcha()->checks)->toBe([])->and(captchaStoredRows())->toBe(0);
})->with('formularios públicos con captcha');

it('con un token que Cloudflare rechaza responde 422 en captcha_token y no guarda nada', function (string $url, array $body) {
    $this->postJson($url, [...$body, 'captcha_token' => FakeCaptchaVerifier::INVALID_TOKEN])->assertStatus(422)
        ->assertJsonValidationErrors(['captcha_token' => 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.']);

    expect(captchaStoredRows())->toBe(0);
})->with('formularios públicos con captcha');

it('si Cloudflare no responde, 503 CAPTCHA_UNAVAILABLE y no guarda nada', function (string $url, array $body) {
    Exceptions::fake();
    captcha()->unavailable = true;

    $this->postJson($url, $body)->assertStatus(503)->assertJsonPath('code', 'CAPTCHA_UNAVAILABLE');

    expect(captchaStoredRows())->toBe(0);
    Exceptions::assertReported(CaptchaUnavailable::class);
})->with('formularios públicos con captcha');

it('con un captcha inválido no revela otros errores del formulario (solo captcha_token)', function (string $url, array $body) {
    User::factory()->for(makeTenant())->create(['email' => 'repetido@farmacia.es']);
    $body['email'] = 'repetido@farmacia.es';
    $body['owner']['email'] = 'repetido@farmacia.es';
    $body['plan'] = ['pharmacies' => 'x'];
    $body['captcha_token'] = FakeCaptchaVerifier::INVALID_TOKEN;

    $response = $this->postJson($url, $body)->assertStatus(422);

    expect(array_keys($response->json('errors')))->toBe(['captcha_token']);
})->with('formularios públicos con captcha');

it('con un captcha válido y otro error en el formulario devuelve ese error', function (string $url, array $body) {
    $body['email'] = 'no-es-email';
    $body['owner']['email'] = 'no-es-email';

    $this->postJson($url, $body)->assertStatus(422)->assertJsonMissingValidationErrors('captcha_token');
})->with('formularios públicos con captcha');

it('un captcha_token vacío, en blanco o en array responde 422 solo en captcha_token sin consultar a Cloudflare', function (string $url, array $body, mixed $token) {
    $response = $this->postJson($url, [...$body, 'captcha_token' => $token])->assertStatus(422);

    expect(array_keys($response->json('errors')))->toBe(['captcha_token'])->and(captcha()->checks)->toBe([]);
})->with('formularios públicos con captcha')->with(['vacío' => [''], 'en blanco' => ['   '], 'array' => [['a']]]);

it('con un token válido guarda y envía a Cloudflare el token y la IP', function (string $url, array $body) {
    $this->postJson($url, $body)->assertCreated();

    expect(captcha()->checks)->toBe([['token' => 'captcha-ok', 'ip' => '127.0.0.1']])
        ->and(captchaStoredRows())->toBeGreaterThan(0);
})->with('formularios públicos con captcha');

it('fuera de local y pruebas, sin TURNSTILE_SECRET_KEY responde 500 y no guarda nada', function (string $url, array $body) {
    Exceptions::fake();
    app()->detectEnvironment(fn () => 'production');
    config(['services.turnstile.secret_key' => null]);

    $this->postJson($url, $body)->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');

    expect(captchaStoredRows())->toBe(0)->and(captcha()->checks)->toBe([]);
    Exceptions::assertReported(RuntimeException::class);
})->with('formularios públicos con captcha');
