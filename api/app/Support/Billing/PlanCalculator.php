<?php

declare(strict_types=1);

namespace App\Support\Billing;

final class PlanCalculator
{
    /**
     * Importes en céntimos. Es informativo: el importe real lo calcula Stripe.
     *
     * @return array{currency: string, lines: list<array{resource: string, quantity: int, unit_amount: int, amount: int}>, subtotal: int, tax_percent: int, tax: int, total: int}
     */
    public static function quote(PlanQuantities $plan, PriceList $prices, int $taxPercent): array
    {
        $lines = [];
        $subtotal = 0;

        foreach (PlanQuantities::RESOURCES as $resource) {
            $amount = $plan->get($resource) * $prices->get($resource);
            $lines[] = ['resource' => $resource, 'quantity' => $plan->get($resource), 'unit_amount' => $prices->get($resource), 'amount' => $amount];
            $subtotal += $amount;
        }

        $tax = intdiv($subtotal * $taxPercent + 50, 100);

        return [
            'currency' => $prices->currency,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'tax_percent' => $taxPercent,
            'tax' => $tax,
            'total' => $subtotal + $tax,
        ];
    }
}
