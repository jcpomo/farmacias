<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Profile\AvatarRequest;
use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Services\Files\FileStorage;
use App\Services\Users\UserService;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class ProfileController extends Controller
{
    public function show(Request $request): UserResource
    {
        return $this->resource($this->actor($request));
    }

    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $this->actor($request);

        DB::transaction(function () use ($user, $request): void {
            $before = $user->only([...UserService::AUDITED_FIELDS, ...UserService::REDACTED_FIELDS]);
            $user->fill($request->validated())->save();
            UserService::recordProfileChanges($user, $before, $user);
        });

        return $this->resource($user);
    }

    /**
     * Cambia la contraseña y revoca todos los tokens salvo el de la sesión actual.
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $this->actor($request);

        DB::transaction(function () use ($user, $request): void {
            $user->forceFill([
                'password' => Hash::make((string) $request->validated('password')),
                'password_set_at' => now(),
            ])->save();

            $others = $user->tokens();
            $current = $user->currentAccessToken();

            // @phpstan-ignore instanceof.alwaysTrue (Sanctum::actingAs usa un token simulado; solo un PersonalAccessToken tiene id)
            if ($current instanceof PersonalAccessToken) {
                $others->whereKeyNot($current->getKey());
            }

            $others->delete();
            Audit::record('user.password_changed', $user, [], $user);
        });

        return response()->json(['data' => ['message' => 'Contraseña actualizada. Se han cerrado tus otras sesiones.']]);
    }

    public function storeAvatar(AvatarRequest $request, FileStorage $storage): UserResource
    {
        $user = $this->actor($request);
        $storage->replaceAvatar($user, $request->upload());

        return $this->resource($user);
    }

    public function destroyAvatar(Request $request, FileStorage $storage): UserResource
    {
        $user = $this->actor($request);
        $storage->deleteAvatar($user);

        return $this->resource($user);
    }

    private function resource(User $user): UserResource
    {
        return new UserResource($user->load([
            'roles',
            'avatar',
            'pharmacies' => fn (BelongsToMany $q) => $q->orderBy('pharmacies.name'),
        ]));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
