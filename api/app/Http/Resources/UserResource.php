<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $avatar = $this->avatar;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'dni' => $this->dni,
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'province' => $this->province,
            'zip_code' => $this->zip_code,
            'active' => (bool) $this->active,
            'role' => $this->getRoleNames()->first(),
            'pharmacies' => $this->pharmacies->map(fn (Pharmacy $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            // Solo en /users (UserController carga la relación con los centros que ve quien consulta); /me no la trae.
            'centers' => $this->whenLoaded('centers', fn (): array => $this->centers
                ->map(fn (Center $c): array => ['id' => $c->id, 'nombre_centro' => $c->nombre_centro])
                ->values()
                ->all()),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'avatar_url' => $avatar === null ? null : app(FileStorage::class)->temporaryUrl($avatar)['url'],
            'has_password' => $this->hasPassword(),
            // Hito 7, §4.1: la web muestra «Restablecer verificación en dos pasos» solo si está activada.
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
