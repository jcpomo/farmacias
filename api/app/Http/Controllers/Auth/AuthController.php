<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Auth\AccountAccess;
use App\Services\Auth\SessionIssuer;
use App\Services\Auth\SessionPayload;
use App\Services\Auth\TwoFactorChallenges;
use App\Support\Api\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const DUMMY_HASH = '$2y$12$YqIO0V2Z//f4ZF7Zbmn1E.oJDfeAT32Hj8C.bVHeq1SssxsFaCO4W';

    public function __construct(
        private readonly AccountAccess $access,
        private readonly SessionPayload $payload,
        private readonly SessionIssuer $sessions,
        private readonly TwoFactorChallenges $challenges,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', $request->string('email')->toString())->first();

        // Se comprueba siempre un hash para que el tiempo no revele si el email existe.
        $hash = $user === null ? self::DUMMY_HASH : $user->password;

        if (! Hash::check($request->string('password')->toString(), $hash) || $user === null) {
            $this->recordFailedLogin($user);

            throw new ApiException(ErrorCode::InvalidCredentials, 'Email o contraseña incorrectos.', 401);
        }

        try {
            $this->access->assertCanAccess($user);
        } catch (ApiException $e) {
            $this->recordFailedLogin($user);

            throw $e;
        }

        $device = $this->deviceName($request);

        // Con la verificación activada, la contraseña no basta (hito 7, §4.1): reto de un solo uso y POST /auth/two-factor.
        if ($user->hasTwoFactorEnabled()) {
            return response()->json(['data' => ['two_factor' => true, 'challenge' => $this->challenges->create($user, $device)]]);
        }

        return response()->json(['data' => $this->sessions->issue($user, $device)]);
    }

    /**
     * Login fallido de un usuario existente (hito 6C, §3.3): en su cliente, sin autor («Desconocido») y con la IP. Un
     * email que no existe no se registra, y recordForUserTenant ignora a los usuarios sin cliente (Super-administrador).
     * La respuesta no cambia: se registra justo antes de lanzar la misma excepción.
     */
    private function recordFailedLogin(?User $user): void
    {
        if ($user !== null) {
            Audit::recordForUserTenant('auth.login_failed', $user, null, Audit::UNKNOWN_ACTOR);
        }
    }

    private function deviceName(LoginRequest $request): string
    {
        $name = $request->input('device_name');

        return is_string($name) && $name !== '' ? $name : 'web';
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

        // @phpstan-ignore instanceof.alwaysTrue (Sanctum::actingAs usa un mock de PersonalAccessToken; TransientToken solo aparece en auth con cookie/stateful)
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['data' => ['message' => 'Sesión cerrada.']]);
    }
}
