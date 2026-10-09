<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CenterInvitation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * `centers.create` cubre crear e invitar (spec §2). Una invitación no visible responde 404; visible sin permiso, 403.
 */
final class CenterInvitationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('centers.create');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('centers.create');
    }

    public function delete(User $user, CenterInvitation $invitation): Response
    {
        return $this->authorizeOn($user, $invitation);
    }

    public function resend(User $user, CenterInvitation $invitation): Response
    {
        return $this->authorizeOn($user, $invitation);
    }

    private function authorizeOn(User $user, CenterInvitation $invitation): Response
    {
        if (! CenterInvitation::query()->visibleTo($user)->whereKey($invitation->id)->exists()) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo('centers.create') ? Response::allow() : Response::deny();
    }
}
