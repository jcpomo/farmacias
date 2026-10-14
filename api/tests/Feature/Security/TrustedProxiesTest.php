<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Route::get('api/__proxy-test', fn (Request $request) => response()->json([
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'host' => $request->getHost(),
    ]));
});

function proxyTestRequest(string $remoteAddr): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
        ->withHeaders([
            'X-Forwarded-For' => '83.45.10.2',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'api.gesfar.test',
            'X-Forwarded-Port' => '443',
        ])
        ->getJson('/api/__proxy-test');
}

it('con TRUSTED_PROXIES toma la IP, el esquema y el host de las cabeceras de Traefik', function () {
    config(['trustedproxy.proxies' => '172.18.0.0/16']);

    proxyTestRequest('172.18.0.5')->assertOk()
        ->assertJson(['ip' => '83.45.10.2', 'secure' => true, 'host' => 'api.gesfar.test']);
});

it('ignora las cabeceras X-Forwarded de quien no es el proxy de confianza', function () {
    config(['trustedproxy.proxies' => '172.18.0.0/16']);

    proxyTestRequest('10.1.2.3')->assertOk()
        ->assertJson(['ip' => '10.1.2.3', 'secure' => false, 'host' => 'localhost']);
});

it('sin TRUSTED_PROXIES no confía en ninguna cabecera', function () {
    config(['trustedproxy.proxies' => null]);

    proxyTestRequest('172.18.0.5')->assertOk()
        ->assertJson(['ip' => '172.18.0.5', 'secure' => false]);
});
