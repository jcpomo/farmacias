<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BillingStatus;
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
            'billing_status' => BillingStatus::Active,
            'max_pharmacies' => 10,
            'max_centers' => 10,
            'max_users' => 20,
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

    public function trialing(): static
    {
        return $this->state(['billing_status' => BillingStatus::Trialing, 'trial_ends_at' => now()->addDays(15)]);
    }

    public function pastDue(): static
    {
        return $this->state(['billing_status' => BillingStatus::PastDue]);
    }

    public function expired(): static
    {
        return $this->state([
            'billing_status' => BillingStatus::Expired,
            'trial_ends_at' => now()->subDay(),
            'billing_blocked_at' => now()->subDay(),
            'purge_scheduled_at' => now()->addDays(29),
        ]);
    }

    public function complimentary(): static
    {
        return $this->state(['billing_status' => BillingStatus::Complimentary, 'trial_ends_at' => null]);
    }
}
