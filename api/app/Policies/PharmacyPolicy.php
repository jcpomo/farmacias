<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Pharmacy;
use App\Models\User;
use Illuminate\Auth\Access\Response;

final class PharmacyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->checkPermissionTo('pharmacies.view');
    }

    public function view(User $user, Pharmacy $pharmacy): Response
    {
        return $this->authorizeOn($user, $pharmacy, 'pharmacies.view');
    }

    public function create(User $user): bool
    {
        return $user->checkPermissionTo('pharmacies.create');
    }

    public function update(User $user, Pharmacy $pharmacy): Response
    {
        return $this->authorizeOn($user, $pharmacy, 'pharmacies.update');
    }

    public function delete(User $user, Pharmacy $pharmacy): Response
    {
        return $this->authorizeOn($user, $pharmacy, 'pharmacies.delete');
    }

    /**
     * Una farmacia no visible responde 404 (no se revela que existe); visible pero sin permiso, 403.
     */
    private function authorizeOn(User $user, Pharmacy $pharmacy, string $permission): Response
    {
        if (! Pharmacy::query()->visibleTo($user)->whereKey($pharmacy->id)->exists()) {
            return Response::denyAsNotFound();
        }

        return $user->checkPermissionTo($permission) ? Response::allow() : Response::deny();
    }
}
