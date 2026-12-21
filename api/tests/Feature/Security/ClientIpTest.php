<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Http\ClientIp;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

const PROXY_SECRET = 'secreto-compartido-de-pruebas-0123456789abcdef';

/**
 * @param  array<string, string>  $headers
 */
function clientIpRequest(array $headers = [], string $remoteAddr = '172.18.0.5'): Request
{
    $server = ['REMOTE_ADDR' => $remoteAddr];
    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return Request::create('/api/auth/login', 'POST', ['email' => 'ana@f.es'], server: $server);
}

/** Cabeceras que añade el servidor de Next al llamar a la API en nombre del navegador. */
function proxiedFrom(string $clientIp, string $secret = PROXY_SECRET): array
{
    return [ClientIp::CLIENT_IP_HEADER => $clientIp, ClientIp::SECRET_HEADER => $secret];
}

it('sin secreto configurado ignora las cabeceras del servidor de la web', function () {
    config(['gesfar.app.internal_proxy_secret' => null]);

    expect(ClientIp::for(clientIpRequest(proxiedFrom('83.45.10.2'))))->toBe('172.18.0.5')
        ->and(ClientIp::for(clientIpRequest(proxiedFrom('83.45.10.2', ''))))->toBe('172.18.0.5');
});

it('con un secreto incorrecto o sin él ignora la IP de la cabecera', function () {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);

    expect(ClientIp::for(clientIpRequest(proxiedFrom('83.45.10.2', 'otro'))))->toBe('172.18.0.5')
        ->and(ClientIp::for(clientIpRequest([ClientIp::CLIENT_IP_HEADER => '83.45.10.2'])))->toBe('172.18.0.5')
        ->and(ClientIp::for(clientIpRequest()))->toBe('172.18.0.5');
});

it('con el secreto correcto usa la IP del navegador solo si es una IP válida', function () {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);

    expect(ClientIp::for(clientIpRequest(proxiedFrom('83.45.10.2'))))->toBe('83.45.10.2')
        ->and(ClientIp::for(clientIpRequest(proxiedFrom('2001:db8::7'))))->toBe('2001:db8::7')
        ->and(ClientIp::for(clientIpRequest(proxiedFrom('no-es-una-ip'))))->toBe('172.18.0.5')
        ->and(ClientIp::for(clientIpRequest(proxiedFrom('83.45.10.2, 10.0.0.1'))))->toBe('172.18.0.5');
});

it('agrupa las IPv6 por su /64 y deja las IPv4 tal cual', function () {
    expect(ClientIp::bucket('83.45.10.2'))->toBe('83.45.10.2')
        ->and(ClientIp::bucket('2001:db8:1:2:aaaa:bbbb:cccc:dddd'))->toBe('2001:db8:1:2::/64')
        ->and(ClientIp::bucket('2001:db8:1:2::1'))->toBe('2001:db8:1:2::/64')
        ->and(ClientIp::bucket('2001:db8:1:3::1'))->toBe('2001:db8:1:3::/64');
});

it('los limitadores por IP usan la IP que reenvía el servidor de la web', function (string $limiter) {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);

    $limits = RateLimiter::limiter($limiter)(clientIpRequest(proxiedFrom('83.45.10.2')));
    $keys = array_map(fn (Limit $limit): string => $limit->key, is_array($limits) ? $limits : [$limits]);

    expect(implode(' ', $keys))->toContain('83.45.10.2')->not->toContain('172.18.0.5');
})->with(['login', 'two-factor', 'password', 'demo', 'signup', 'center-invitation', 'health', 'client-errors', 'two-factor-manage']);

it('con el secreto correcto, dos navegadores no comparten el cupo de 30 logins por minuto', function () {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);
    $users = User::factory()->for(makeTenant())->count(31)->create();

    foreach ($users->take(30) as $user) {
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'mala'], proxiedFrom('83.45.10.2'))
            ->assertStatus(401);
    }

    $this->postJson('/api/auth/login', ['email' => $users->last()->email, 'password' => 'mala'], proxiedFrom('83.45.10.2'))
        ->assertStatus(429);
    $this->postJson('/api/auth/login', ['email' => $users->last()->email, 'password' => 'mala'], proxiedFrom('90.1.2.3'))
        ->assertStatus(401);
});

it('sin el secreto correcto, la IP falsa de la cabecera no abre un cupo nuevo', function () {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);
    $users = User::factory()->for(makeTenant())->count(31)->create();

    foreach ($users->take(30) as $i => $user) {
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'mala'], proxiedFrom("83.45.10.{$i}", 'falso'))
            ->assertStatus(401);
    }

    $this->postJson('/api/auth/login', ['email' => $users->last()->email, 'password' => 'mala'], proxiedFrom('90.1.2.3', 'falso'))
        ->assertStatus(429);
});

it('con el secreto correcto, el segundo paso del login cuenta por navegador', function () {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);

    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/auth/two-factor', ['challenge' => Str::random(64), 'code' => '123456'], proxiedFrom('83.45.10.2'))
            ->assertStatus(401);
    }

    $this->postJson('/api/auth/two-factor', ['challenge' => Str::random(64), 'code' => '123456'], proxiedFrom('83.45.10.2'))
        ->assertStatus(429);
    $this->postJson('/api/auth/two-factor', ['challenge' => Str::random(64), 'code' => '123456'], proxiedFrom('90.1.2.3'))
        ->assertStatus(401);
});

it('la auditoría del login guarda la IP del navegador que reenvía la web', function () {
    config(['gesfar.app.internal_proxy_secret' => PROXY_SECRET]);
    $tenant = makeTenant();
    $user = makeTenantUser($tenant);

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'mala'], proxiedFrom('83.45.10.2'))
        ->assertStatus(401);

    $entries = auditEntries($tenant, 'auth.login_failed');

    expect($entries)->toHaveCount(1)->and($entries[0]->ip)->toBe('83.45.10.2');
});

it('el secreto de la configuración ignora espacios y saltos de línea al final, como la web', function () {
    $previous = getenv('INTERNAL_PROXY_SECRET');

    try {
        putenv('INTERNAL_PROXY_SECRET=  '.PROXY_SECRET."\n");
        expect((require config_path('gesfar/app.php'))['internal_proxy_secret'])->toBe(PROXY_SECRET);

        putenv("INTERNAL_PROXY_SECRET= \n");
        expect((require config_path('gesfar/app.php'))['internal_proxy_secret'])->toBeNull();
    } finally {
        putenv($previous === false ? 'INTERNAL_PROXY_SECRET' : "INTERNAL_PROXY_SECRET={$previous}");
    }
});
