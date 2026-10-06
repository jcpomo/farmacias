<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Auth\AccountAccess;
use App\Services\Auth\SessionPayload;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function __construct(
        private readonly AccountAccess $access,
        private readonly SessionPayload $payload,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email')->toString())->first();

        if ($user === null || ! Hash::check($request->string('password')->toString(), $user->password)) {
            throw new ApiException(ErrorCode::InvalidCredentials, 'Email o contraseña incorrectos.', 401);
        }

        $this->access->assertCanAccess($user);

        $token = $user->createToken($request->string('device_name', 'web')->toString())->plainTextToken;
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json(['data' => ['token' => $token] + $this->payload->for($user)]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->access->assertCanAccess($user);

        return response()->json(['data' => $this->payload->for($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        // @phpstan-ignore instanceof.alwaysTrue (en tests actingAs usa un TransientToken)
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['data' => ['message' => 'Sesión cerrada.']]);
    }
}
