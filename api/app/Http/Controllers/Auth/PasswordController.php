<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        Password::broker('users')->sendResetLink(['email' => $request->string('email')->toString()]);

        return response()->json(['data' => ['message' => 'Si el email está registrado, recibirás un enlace para restablecer la contraseña.']]);
    }

    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        $broker = $request->string('type')->toString() === 'set' ? 'new_users' : 'users';

        $status = Password::broker($broker)->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password): void {
                DB::transaction(function () use ($user, $password): void {
                    $user->forceFill([
                        'password' => Hash::make($password),
                        'password_set_at' => now(),
                        'remember_token' => Str::random(60),
                    ])->save();
                    $user->tokens()->delete();
                    // Restablecer o crear la contraseña desde el enlace: sin valores, el propio usuario como autor.
                    Audit::recordForUserTenant('user.password_changed', $user, $user);
                });
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => ['El enlace no es válido o ha caducado. Solicita uno nuevo.']]);
        }

        return response()->json(['data' => ['message' => 'Contraseña guardada. Ya puedes iniciar sesión.']]);
    }
}
