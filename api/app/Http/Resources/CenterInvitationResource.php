<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CenterInvitation;
use App\Models\Pharmacy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CenterInvitation
 */
class CenterInvitationResource extends JsonResource
{
    private ?string $plainUrl = null;

    /**
     * La URL con el token solo se añade al crear o reenviar (spec §3.5).
     */
    public function withUrl(string $url): static
    {
        $this->plainUrl = $url;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invitation = $this->resource;
        assert($invitation instanceof CenterInvitation);

        /** @var Collection<int, Pharmacy> $pharmacies */
        $pharmacies = $invitation->relationLoaded('pharmacies') ? $invitation->getRelation('pharmacies') : new Collection;
        $creator = $invitation->creator;
        $center = $invitation->center;

        $data = [
            'id' => $invitation->id,
            'status' => $invitation->status()->value,
            'email' => $invitation->email,
            'pharmacies' => $pharmacies->map(fn (Pharmacy $pharmacy): array => ['id' => $pharmacy->id, 'name' => $pharmacy->name])->values()->all(),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'used_at' => $invitation->used_at?->toIso8601String(),
            'revoked_at' => $invitation->revoked_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
            'created_by' => $creator !== null ? ['id' => $creator->id, 'name' => trim($creator->name.' '.$creator->last_name)] : null,
            'center' => $center !== null ? ['id' => $center->id, 'nombre_centro' => $center->nombre_centro] : null,
        ];

        return $this->plainUrl !== null ? [...$data, 'url' => $this->plainUrl] : $data;
    }
}
