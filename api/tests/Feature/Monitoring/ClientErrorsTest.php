<?php

declare(strict_types=1);

use App\Models\ErrorReport;
use App\Models\User;
use App\Support\Auth\TwoFactorPolicy;
use App\Support\Permissions\BaseRole;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
    Mail::fake();
});

afterEach(function () {
    Cache::store(config('gesfar.monitoring.cache_store'))->flush();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function clientErrorPayload(array $overrides = []): array
{
    return array_merge([
        'source' => 'web-browser',
        'message' => 'TypeError: Cannot read properties of undefined (reading "id")',
        'stack' => "TypeError: Cannot read properties of undefined\n    at CenterCard (https://gestor.example.test/_next/static/chunks/app.js:10:5)\n    at renderWithHooks (react-dom.js:1:2)",
        'path' => '/centros/12',
        'release' => 'abc1234',
    ], $overrides);
}

it('registra un error de la web y responde 204 sin sesión', function () {
    $this->postJson('/api/client-errors', clientErrorPayload(), ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'])
        ->assertNoContent();

    $report = ErrorReport::query()->sole();
    expect($report->source)->toBe('web-browser')
        ->and($report->exception_class)->toBe('Error')
        ->and($report->message)->toBe('TypeError: Cannot read properties of undefined (reading "id")')
        ->and($report->file)->toBe('at CenterCard (https://gestor.example.test/_next/static/chunks/app.js:10:5)')
        ->and($report->trace)->toContain('renderWithHooks')
        ->and($report->last_context)->toMatchArray([
            'path' => '/centros/12',
            'release' => 'abc1234',
            'tenant_id' => null,
            'user_id' => null,
            'user_agent' => 'Chrome 120 / Windows',
        ]);
});

it('acepta los errores del servidor de Next', function () {
    $this->postJson('/api/client-errors', clientErrorPayload(['source' => 'web-server', 'stack' => null, 'release' => null]))
        ->assertNoContent();

    expect(ErrorReport::query()->sole()->source)->toBe('web-server');
});

it('con un token de Sanctum válido añade el usuario y el cliente', function () {
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    $token = $user->createToken('web')->plainTextToken;

    $this->postJson('/api/client-errors', clientErrorPayload(), ['Authorization' => 'Bearer '.$token])->assertNoContent();

    expect(ErrorReport::query()->sole()->last_context)->toMatchArray(['tenant_id' => $tenant->id, 'user_id' => $user->id]);
});

it('con el token de un Super-administrador añade su usuario y ningún cliente', function () {
    $admin = User::factory()->superadmin()->create();
    $token = $admin->createToken('web')->plainTextToken;

    $this->postJson('/api/client-errors', clientErrorPayload(), ['Authorization' => 'Bearer '.$token])->assertNoContent();

    expect(ErrorReport::query()->sole()->last_context)->toMatchArray(['tenant_id' => null, 'user_id' => $admin->id]);
});

it('acepta el token de solo configuración de la verificación en dos pasos, con su propio cliente', function () {
    makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    $tenant = makeTenant();
    $user = makeTenantUser($tenant, role: BaseRole::OWNER);
    $token = $user->createToken('web', [TwoFactorPolicy::SETUP_ABILITY])->plainTextToken;

    $this->postJson('/api/client-errors', clientErrorPayload(), ['Authorization' => 'Bearer '.$token])->assertNoContent();

    expect(ErrorReport::query()->sole()->last_context)->toMatchArray(['tenant_id' => $tenant->id, 'user_id' => $user->id]);
});

it('con un token inválido o caducado lo registra igual, sin usuario', function (string $header) {
    $this->postJson('/api/client-errors', clientErrorPayload(), ['Authorization' => $header])->assertNoContent();

    expect(ErrorReport::query()->sole()->last_context)->toMatchArray(['tenant_id' => null, 'user_id' => null]);
})->with([
    'formato raro' => ['Bearer no-es-un-token'],
    'id inexistente' => ['Bearer 999999|'.str_repeat('a', 40)],
    'sin Bearer' => ['Basic dXNlcjpwYXNz'],
]);

it('con un token caducado lo registra sin usuario', function () {
    $user = makeTenantUser(makeTenant(), role: BaseRole::OWNER);
    $token = $user->createToken('web', expiresAt: now()->subMinute())->plainTextToken;

    $this->postJson('/api/client-errors', clientErrorPayload(), ['Authorization' => 'Bearer '.$token])->assertNoContent();

    expect(ErrorReport::query()->sole()->last_context)->toMatchArray(['tenant_id' => null, 'user_id' => null]);
});

it('valida estrictamente los campos y sus longitudes', function (array $overrides, string $field) {
    $this->postJson('/api/client-errors', clientErrorPayload($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(ErrorReport::query()->count())->toBe(0);
})->with([
    'sin origen' => [['source' => null], 'source'],
    'origen api' => [['source' => 'api'], 'source'],
    'origen desconocido' => [['source' => 'otro'], 'source'],
    'sin mensaje' => [['message' => ''], 'message'],
    'mensaje no texto' => [['message' => ['a']], 'message'],
    'mensaje largo' => [['message' => str_repeat('a', 1001)], 'message'],
    'pila larga' => [['stack' => str_repeat('a', 10001)], 'stack'],
    'sin ruta' => [['path' => null], 'path'],
    'ruta que no empieza por /' => [['path' => 'https://gestor.example.test/centros'], 'path'],
    'ruta larga' => [['path' => '/'.str_repeat('a', 2000)], 'path'],
    'versión larga' => [['release' => str_repeat('a', 65)], 'release'],
]);

it('solo guarda los campos conocidos y limpia la ruta, el token de invitación y los datos personales', function () {
    $token = str_repeat('Ab1', 21).'x';

    $this->postJson('/api/client-errors', clientErrorPayload([
        'message' => 'Fallo para ana@example.com',
        'stack' => "Error\n    at submit (https://gestor.example.test/invitacion-centro/{$token}/paso:3:7)",
        'path' => "/invitacion-centro/{$token}?email=ana@example.com#paso-2",
        'password' => 'secreto123',
        'body' => ['nombre' => 'Ana'],
    ]))->assertNoContent();

    $report = ErrorReport::query()->sole();
    $stored = json_encode($report->toArray());
    expect($report->last_context['path'])->toBe('/invitacion-centro/[token]')
        ->and($report->message)->toBe('Fallo para [email]')
        ->and($stored)->not->toContain($token)
        ->not->toContain('ana@example.com')
        ->not->toContain('secreto123')
        ->not->toContain('Ana');
});

it('es pública y lleva su limitador de 10 por minuto por IP', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn (RouteDefinition $r): bool => $r->uri() === 'api/client-errors');

    expect($route)->not->toBeNull()
        ->and($route->methods())->toContain('POST')
        ->and($route->gatherMiddleware())->toContain('throttle:client-errors')
        ->and($route->gatherMiddleware())->not->toContain('auth:sanctum');

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/client-errors', clientErrorPayload())->assertNoContent();
    }

    $this->postJson('/api/client-errors', clientErrorPayload())->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.99'])
        ->postJson('/api/client-errors', clientErrorPayload())
        ->assertNoContent();

    expect(ErrorReport::query()->sole()->occurrences)->toBe(11);
});

it('cuenta las IPv6 por su /64 en el limitador', function () {
    for ($i = 1; $i <= 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => "2001:db8:1:2::{$i}"])
            ->postJson('/api/client-errors', clientErrorPayload())->assertNoContent();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff::1'])
        ->postJson('/api/client-errors', clientErrorPayload())->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
        ->postJson('/api/client-errors', clientErrorPayload())->assertNoContent();
});
