<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Pharmacy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Pharmacy>
 */
class PharmacyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Farmacia '.fake()->lastName(),
            'nif' => fake()->bothify('########?'),
            'address' => fake()->streetAddress(),
            'city' => 'Valencia',
            'province' => 'Valencia',
            'zip_code' => fake()->numerify('46###'),
            'phone' => fake()->numerify('96#######'),
        ];
    }
}
