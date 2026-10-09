<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Center;
use App\Models\User;
use Illuminate\Auth\Access\Response;

final class CenterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('centers.view');
    }

    public function view(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.view');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('centers.create');
    }

    /**
     * Editar los pasos, la ubicación, la foto y los técnicos.
     */
    public function update(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.update');
    }

    public function delete(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.delete');
    }

    /**
     * La papelera usa el mismo permiso que borrar.
     */
    public function restore(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.delete');
    }

    public function manageDocuments(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.manage_documents');
    }

    public function downloadReport(User $user, Center $center): Response
    {
        return $this->authorizeOn($user, $center, 'centers.download_report');
    }

    /**
     * Un centro no visible responde 404 (no se revela que existe); visible pero sin permiso, 403.
     */
    private function authorizeOn(User $user, Center $center, string $permission): Response
    {
        if (! $center->isVisibleTo($user)) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
