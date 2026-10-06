<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\TenantStatus;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Farmacia '.fake()->lastName(),
            'cif' => fake()->bothify('B########'),
            'contact_email' => fake()->unique()->safeEmail(),
            'contact_phone' => fake()->numerify('6########'),
            'status' => TenantStatus::Active,
        ];
    }

    public function suspended(): static
    {
        return $this->state(['status' => TenantStatus::Suspended, 'suspended_at' => now()]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => TenantStatus::Cancelled, 'cancelled_at' => now()]);
    }
}
