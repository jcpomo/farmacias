<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\TwoFactorAuthenticator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * DELETE /users/{user}/two-factor (hito 7, §4.1): el Titular restablece la verificación de alguien que perdió el móvil
 * y sus códigos. Borra secreto y códigos, cierra sus sesiones y retos y lo audita. La autorización es UserPolicy::resetTwoFactor.
 */
final class UserTwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    public function destroy(Request $request, User $user): Response
    {
        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($user, $actor): void {
            // Orden de bloqueo (ver TwoFactorChallenges): primero el usuario, después sus retos (los borra reset()).
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (! $locked->hasTwoFactorEnabled()) {
                throw ApiException::invalidTransition('Este usuario no tiene activada la verificación en dos pasos.');
            }

            $this->twoFactor->reset($locked);
            Audit::record('user.two_factor_reset', $locked, [], $actor);
        });

        return response()->noContent();
    }
}
