<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Support\Api\ErrorCode;
use App\Support\Permissions\RoleCeiling;
use Illuminate\Auth\Access\Response;

final class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->checkPermissionTo('users.view');
    }

    public function view(User $actor, User $target): Response
    {
        return $this->authorizeOn($actor, $target, 'users.view');
    }

    public function create(User $actor): bool
    {
        return $actor->checkPermissionTo('users.create');
    }

    public function update(User $actor, User $target): Response
    {
        return $this->authorizeOn($actor, $target, 'users.update');
    }

    public function delete(User $actor, User $target): Response
    {
        return $this->authorizeOn($actor, $target, 'users.delete');
    }

    /**
     * Documentos privados: el propio usuario los ve; el resto necesita users.update sobre él.
     */
    public function viewFiles(User $actor, User $target): Response
    {
        if ($actor->is($target)) {
            return Response::allow();
        }

        return $this->authorizeOn($actor, $target, 'users.update');
    }

    /**
     * Un usuario no visible responde 404; visible pero sin permiso, 403.
     */
    private function authorizeOn(User $actor, User $target, string $permission): Response
    {
        if (! User::query()->visibleTo($actor)->whereKey($target->id)->exists()) {
            return Response::denyAsNotFound();
        }

        if (! $actor->checkPermissionTo($permission)) {
            return Response::deny();
        }

        if ($permission === 'users.view') {
            return Response::allow();
        }

        return $this->managesWithinCeiling($actor, $target);
    }

    /**
     * Gestionar (datos, email, estado, borrado, invitación, documentos) tiene techo; ver no:
     * solo un Titular modifica a otro Titular, y quien no es Titular solo gestiona a usuarios cuyo rol
     * no tenga permisos que él no tiene.
     */
    private function managesWithinCeiling(User $actor, User $target): Response
    {
        if ($target->isOwner() && ! $actor->isOwner()) {
            return Response::deny('Solo un Titular puede gestionar a otro Titular.', ErrorCode::Forbidden->value);
        }

        if (! RoleCeiling::allows($actor, RoleCeiling::roleOf($target))) {
            return Response::deny('No puedes gestionar a un usuario con permisos que tú no tienes.', ErrorCode::Forbidden->value);
        }

        return Response::allow();
    }
}
