<?php

declare(strict_types=1);

use App\Support\Billing\PlanCalculator;
use App\Support\Billing\PlanQuantities;
use App\Support\Billing\PriceList;

it('calcula líneas, subtotal, IVA redondeado y total en céntimos', function () {
    $quote = PlanCalculator::quote(new PlanQuantities(2, 2, 4), new PriceList(4900, 2900, 990, 'eur'), 21);

    expect($quote['lines'])->toBe([
        ['resource' => 'pharmacies', 'quantity' => 2, 'unit_amount' => 4900, 'amount' => 9800],
        ['resource' => 'centers', 'quantity' => 2, 'unit_amount' => 2900, 'amount' => 5800],
        ['resource' => 'users', 'quantity' => 4, 'unit_amount' => 990, 'amount' => 3960],
    ])
        ->and($quote['subtotal'])->toBe(19560)
        ->and($quote['tax'])->toBe(4108)
        ->and($quote['total'])->toBe(23668)
        ->and($quote['currency'])->toBe('eur')
        ->and($quote['tax_percent'])->toBe(21);
});

it('redondea el IVA al céntimo más cercano', function () {
    // 21 % de 1050 = 220,5 → 221
    expect(PlanCalculator::quote(new PlanQuantities(1, 0, 1), new PriceList(1000, 0, 50, 'eur'), 21)['tax'])->toBe(221);
});

it('PlanQuantities expone los recursos por nombre', function () {
    $plan = PlanQuantities::fromArray(['pharmacies' => '3', 'centers' => 0, 'users' => 5]);

    expect($plan->get('pharmacies'))->toBe(3)
        ->and($plan->toArray())->toBe(['pharmacies' => 3, 'centers' => 0, 'users' => 5]);
});
