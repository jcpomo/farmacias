<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * Sin roles.manage (formulario de usuarios) no se incluye la matriz de permisos.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $withPermissions = $viewer instanceof User && $viewer->checkPermissionTo('roles.manage');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'protected' => (bool) $this->is_protected,
            'users_count' => (int) ($this->users_count ?? $this->users()->count()),
            'permissions' => $this->when($withPermissions, fn (): array => $this->permissions->pluck('name')->sort()->values()->all()),
        ];
    }
}
