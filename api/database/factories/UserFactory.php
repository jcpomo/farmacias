<?php

namespace Database\Factories;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Todo usuario que no es super-administrador tiene cliente (CHECK de users, hito 7). for($tenant) y
            // superadmin() lo sustituyen sin crear el cliente de más.
            'tenant_id' => Tenant::factory(),
            'name' => fake()->name(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'password_set_at' => now(),
            'remember_token' => Str::random(10),
            'active' => true,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function superadmin(): static
    {
        return $this->state(['is_superadmin' => true, 'tenant_id' => null]);
    }

    /**
     * Usuario invitado que todavía no ha creado su contraseña.
     */
    public function invited(): static
    {
        return $this->state(['password_set_at' => null]);
    }

    public function inactive(): static
    {
        return $this->state(['active' => false]);
    }
}
