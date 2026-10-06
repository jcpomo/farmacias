<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DemoRequestStatus;
use App\Models\DemoRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DemoRequest>
 */
class DemoRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'contact_name' => fake()->name(),
            'pharmacy_name' => 'Farmacia '.fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('6########'),
            'province' => 'Valencia',
            'num_pharmacies' => 1,
            'message' => fake()->sentence(),
            'privacy_accepted_at' => now(),
            'status' => DemoRequestStatus::New,
        ];
    }
}
