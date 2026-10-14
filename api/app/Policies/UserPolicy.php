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
     * Restablecer la verificación en dos pasos de otro usuario (hito 7, §4.1): solo un Titular, sobre alguien a quien ve
     * y puede gestionar (techo de privilegios). La propia se desactiva o regenera desde /me/two-factor.
     */
    public function resetTwoFactor(User $actor, User $target): Response
    {
        if (! User::query()->visibleTo($actor)->whereKey($target->id)->exists()) {
            return Response::denyAsNotFound();
        }

        if (! $actor->isOwner()) {
            return Response::deny('Solo un Titular puede restablecer la verificación en dos pasos.', ErrorCode::Forbidden->value);
        }

        if ($actor->is($target)) {
            return Response::deny('Tu propia verificación en dos pasos se gestiona desde tu perfil.', ErrorCode::Forbidden->value);
        }

        return $this->managesWithinCeiling($actor, $target);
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
     * Gestionar (datos, email, estado, borrado, invitación, documentos) tiene techo; ver no (RoleCeiling::manageDenial).
     */
    private function managesWithinCeiling(User $actor, User $target): Response
    {
        $denial = RoleCeiling::manageDenial($actor, $target);

        return $denial === null ? Response::allow() : Response::deny($denial, ErrorCode::Forbidden->value);
    }
}
