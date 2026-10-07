<?php

declare(strict_types=1);

return [
    'trial_days' => 15,
    'purge_after_days' => 30,
    'trial_reminder_days' => [3, 1],
    'purge_reminder_days' => [7, 1],
    'checkout_min_trial_hours' => 48,
    'currency' => 'eur',
    'tax_percent' => 21,
    'tax_rate_id' => env('STRIPE_TAX_RATE_ID'),
    'prices' => [
        'pharmacies' => env('STRIPE_PRICE_PHARMACY'),
        'centers' => env('STRIPE_PRICE_CENTER'),
        'users' => env('STRIPE_PRICE_USER'),
    ],
    'limits' => [
        'pharmacies' => ['min' => 1, 'max' => 50],
        'centers' => ['min' => 0, 'max' => 200],
        'users' => ['min' => 1, 'max' => 500],
    ],
    'stripe_dashboard_url' => rtrim((string) env('STRIPE_DASHBOARD_URL', 'https://dashboard.stripe.com/test'), '/'),
];
