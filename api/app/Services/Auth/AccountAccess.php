<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ErrorCode;

final class AccountAccess
{
    public function assertCanAccess(User $user): void
    {
        if (! $user->active) {
            throw new ApiException(ErrorCode::UserDisabled, 'Tu usuario está desactivado. Contacta con el responsable de tu farmacia.', 403);
        }

        if ($user->tenant_id === null && ! $user->is_superadmin) {
            throw new ApiException(ErrorCode::UserDisabled, 'Tu usuario no tiene acceso. Contacta con soporte.', 403);
        }

        if ($user->tenant_id !== null && ! $user->tenant?->isActive()) {
            throw new ApiException(ErrorCode::TenantSuspended, 'La cuenta de tu farmacia no está activa. Contacta con soporte.', 403);
        }
    }
}
