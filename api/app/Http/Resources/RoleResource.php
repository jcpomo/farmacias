<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Role;
use App\Models\User;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * Sin roles.manage (formulario de usuarios) no se incluye la matriz de permisos. `assignable` dice si quien pide
     * puede dar el rol a un usuario.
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
            // Si quien pide puede asignar este rol a un usuario (rol Titular y techo de privilegios).
            'assignable' => $viewer instanceof User && RoleCeiling::canAssign($viewer, $this->resource),
            // Rol limitado a sus centros asignados (técnicos). El Titular tiene todos los permisos, también esta
            // restricción, pero ve todos los centros. Sin roles.manage también: la web decide con él si pide centros.
            'centers_assigned_only' => $this->name !== BaseRole::OWNER
                && $this->permissions->contains('name', 'centers.view_assigned_only'),
            'permissions' => $this->when($withPermissions, fn (): array => $this->permissions->pluck('name')->sort()->values()->all()),
        ];
    }
}
