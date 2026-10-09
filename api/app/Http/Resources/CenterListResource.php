<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Services\Files\FileStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Fila del listado de centros. Necesita `avatar` y `pharmacies` (solo las visibles) cargadas.
 *
 * @mixin Center
 */
class CenterListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $avatar = $this->avatar;

        return [
            'id' => $this->id,
            'nombre_centro' => $this->nombre_centro,
            'ciudad' => $this->ciudad,
            'provincia' => $this->provincia,
            'status' => $this->status,
            'plazas_autorizadas' => $this->plazas_autorizadas,
            'plazas_ocupadas' => $this->plazas_ocupadas,
            'avatar_url' => $avatar === null ? null : app(FileStorage::class)->temporaryUrl($avatar)['url'],
            'pharmacies' => $this->pharmacies->map(fn (Pharmacy $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
