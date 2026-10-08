<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

final class RolePolicy
{
    /**
     * El formulario de usuarios necesita la lista de roles: también se permite con users.create o users.update.
     */
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('roles.manage')
            || $user->checkPermissionTo('users.create')
            || $user->checkPermissionTo('users.update');
    }

    public function view(User $user, Role $role): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }

    public function update(User $user, Role $role): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }

    public function delete(User $user, Role $role): bool
    {
        return $user->checkPermissionTo('roles.manage');
    }
}
