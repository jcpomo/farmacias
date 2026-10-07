<?php

declare(strict_types=1);

use App\Support\Billing\PriceList;
use Illuminate\Support\Facades\Cache;

it('devuelve los precios unitarios, el IVA y los límites', function () {
    billing()->prices = new PriceList(4900, 2900, 990, 'eur');

    $this->getJson('/api/public/pricing')->assertOk()->assertExactJson(['data' => [
        'currency' => 'eur',
        'tax_percent' => 21,
        'unit_amounts' => ['pharmacies' => 4900, 'centers' => 2900, 'users' => 990],
        'limits' => [
            'pharmacies' => ['min' => 1, 'max' => 50],
            'centers' => ['min' => 0, 'max' => 200],
            'users' => ['min' => 1, 'max' => 500],
        ],
    ]]);
});

it('guarda los precios en caché una hora', function () {
    $this->getJson('/api/public/pricing')->assertOk();
    $this->getJson('/api/public/pricing')->assertOk();

    expect(billing()->calls['prices'])->toBe(1);
});

it('si Stripe falla usa el último precio conocido', function () {
    $this->getJson('/api/public/pricing')->assertOk();
    Cache::forget('gesfar.pricing');
    billing()->failPrices = true;

    $this->getJson('/api/public/pricing')->assertOk()->assertJsonPath('data.unit_amounts.pharmacies', 4900);
});

it('si Stripe falla y no hay caché responde 503 con mensaje claro', function () {
    billing()->failPrices = true;

    $this->getJson('/api/public/pricing')->assertStatus(503)
        ->assertJsonPath('message', 'Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.');
});
