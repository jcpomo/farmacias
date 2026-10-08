<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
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
     * Un usuario no visible responde 404; visible pero sin permiso, 403.
     */
    private function authorizeOn(User $actor, User $target, string $permission): Response
    {
        if (! User::query()->visibleTo($actor)->whereKey($target->id)->exists()) {
            return Response::denyAsNotFound();
        }

        return $actor->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
