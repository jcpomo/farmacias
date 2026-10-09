<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CenterInvitation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Se crea dentro de un cliente (inTenant): tenant_id sale del contexto.
 *
 * @extends Factory<CenterInvitation>
 */
class CenterInvitationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'token_hash' => CenterInvitation::hashToken(Str::random(64)),
            'pharmacy_ids' => [],
            'email' => null,
            'expires_at' => now()->addDays(CenterInvitation::TTL_DAYS),
        ];
    }

    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => CenterInvitation::hashToken($token)]);
    }

    public function expired(): static
    {
        return $this->state(['expires_at' => now()->subMinute()]);
    }

    public function used(): static
    {
        return $this->state(['used_at' => now()]);
    }

    public function revoked(): static
    {
        return $this->state(['revoked_at' => now()]);
    }
}
