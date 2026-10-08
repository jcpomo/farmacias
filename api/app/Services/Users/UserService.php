<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PasswordLinks;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanLimits;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class UserService
{
    public const EMAIL_TAKEN = 'Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la desactive o la elimine.';

    private const PROFILE_FIELDS = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
        private readonly UserAssignmentRules $rules,
        private readonly PasswordLinks $passwordLinks,
    ) {}

    /**
     * Alta: email libre → plaza en el plan → reglas de asignación → crear → invitación después del commit.
     *
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest (email ya normalizado)
     * @param  list<int>  $pharmacyIds
     */
    public function create(array $data, array $pharmacyIds, User $actor): User
    {
        $user = DB::transaction(function () use ($data, $pharmacyIds, $actor): User {
            $tenant = $this->lock->acquire();
            $this->assertEmailAvailable((string) $data['email'], null);
            $this->limits->assertCanAdd($tenant, 'users');
            $role = $this->findRole((string) $data['role']);
            $this->rules->assertRole($actor, $role, null);
            $pharmacies = $this->rules->resolvePharmacies($actor, $pharmacyIds, null);

            $user = new User(Arr::only($data, self::PROFILE_FIELDS));
            $user->forceFill(['tenant_id' => $tenant->id, 'password' => Hash::make(Str::random(64)), 'active' => true]);
            $this->saveOrRejectEmail($user);
            $user->assignRole($role);
            $user->pharmacies()->sync($pharmacies);

            return $user;
        });

        $this->passwordLinks->sendSetPasswordLink($user);

        return $user;
    }

    /**
     * En el alta, el email de un usuario desactivado de la misma cuenta da 409 para ofrecer reactivarlo.
     * En cualquier otro caso (otra cuenta, usuario activo, super-administrador, edición) da 422 sin decir de quién es.
     */
    private function assertEmailAvailable(string $email, ?User $except): void
    {
        $query = User::withTrashed()->where('email', $email);

        if ($except !== null) {
            $query->whereKeyNot($except->id);
        }

        $existing = $query->first();

        if ($existing === null) {
            return;
        }

        $reactivable = $except === null
            && $existing->tenant_id === $this->context->id()
            && ! $existing->trashed()
            && ! $existing->active;

        if ($reactivable) {
            throw new ApiException(
                ErrorCode::UserExistsInactive,
                'Este email pertenece a un usuario desactivado de tu cuenta. Puedes reactivarlo.',
                409,
                ['user_id' => $existing->id, 'name' => trim($existing->name.' '.$existing->last_name)],
            );
        }

        throw ValidationException::withMessages(['email' => [self::EMAIL_TAKEN]]);
    }

    private function findRole(string $name): Role
    {
        return Role::query()->inCurrentTenant()
            ->where('name', $name)
            ->where('guard_name', PermissionCatalog::GUARD)
            ->firstOrFail();
    }

    /**
     * Dos altas simultáneas con el mismo email: la segunda choca con el índice único y recibe el mismo 422.
     */
    private function saveOrRejectEmail(User $user): void
    {
        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => [self::EMAIL_TAKEN]]);
        }
    }
}
