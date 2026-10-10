<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\ApiException;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Auth\PasswordLinks;
use App\Services\Centers\TechnicianAssignments;
use App\Support\Api\ErrorCode;
use App\Support\Billing\PlanLimits;
use App\Support\Permissions\BaseRole;
use App\Support\Permissions\PermissionCatalog;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class UserService
{
    public const EMAIL_TAKEN = 'Este email no está disponible. Si pertenece a una persona que trabajaba con otra farmacia, pide a su titular que la elimine.';

    private const PROFILE_FIELDS = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
        private readonly UserAssignmentRules $rules,
        private readonly PasswordLinks $passwordLinks,
        private readonly TechnicianAssignments $technicians,
    ) {}

    /**
     * Alta: email libre → plaza en el plan → reglas de asignación → crear → centros → invitación después del commit.
     *
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest (email ya normalizado)
     * @param  list<int>  $pharmacyIds
     * @param  list<int>|null  $centerIds  null: sin centros asignados
     */
    public function create(array $data, array $pharmacyIds, User $actor, ?array $centerIds = null): User
    {
        $user = DB::transaction(function () use ($data, $pharmacyIds, $actor, $centerIds): User {
            $tenant = $this->lock->acquire();
            $this->assertEmailAvailable((string) $data['email'], null, $actor);
            $this->limits->assertCanAdd($tenant, 'users');
            $role = $this->findRole((string) $data['role']);
            $this->rules->assertRole($actor, $role, null);
            $pharmacies = $this->rules->resolvePharmacies($actor, $pharmacyIds, null);

            $user = new User(Arr::only($data, self::PROFILE_FIELDS));
            $user->forceFill(['tenant_id' => $tenant->id, 'password' => Hash::make(Str::random(64)), 'active' => true]);
            $this->saveOrRejectEmail($user);
            $user->assignRole($role);
            $user->pharmacies()->sync($pharmacies);

            if ($centerIds !== null) {
                $this->technicians->syncForUser($user, $centerIds, $actor);
            }

            return $user;
        });

        $this->passwordLinks->sendSetPasswordLink($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data  datos validados por SaveUserRequest
     * @param  list<int>  $pharmacyIds
     * @param  list<int>|null  $centerIds  null: los centros asignados no cambian
     */
    public function update(User $target, array $data, array $pharmacyIds, User $actor, ?array $centerIds = null): User
    {
        return DB::transaction(function () use ($target, $data, $pharmacyIds, $actor, $centerIds): User {
            $this->lock->acquire();
            // Con el cliente bloqueado se decide sobre el estado actual, no sobre el cargado antes.
            $target->refresh();
            $this->assertEmailAvailable((string) $data['email'], $target, $actor);
            $role = $this->findRole((string) $data['role']);
            $this->rules->assertRole($actor, $role, $target);

            if ($role->name !== BaseRole::OWNER) {
                $this->assertNotLastOwner($target);
            }

            $pharmacies = $this->rules->resolvePharmacies($actor, $pharmacyIds, $target);

            $target->fill(Arr::only($data, self::PROFILE_FIELDS));
            $this->saveOrRejectEmail($target);
            $target->syncRoles([$role]);
            $target->pharmacies()->sync($pharmacies);

            if ($centerIds !== null) {
                $this->technicians->syncForUser($target, $centerIds, $actor);
            }

            return $target;
        });
    }

    public function deactivate(User $target, User $actor): User
    {
        $this->assertNotSelf($target, $actor, 'No puedes desactivar tu propio usuario.');

        return DB::transaction(function () use ($target): User {
            $this->lock->acquire();

            if (! $target->refresh()->active) {
                return $target;
            }

            $this->assertNotLastOwner($target);
            $this->assertNotDriving($target);
            $target->forceFill(['active' => false])->save();
            $target->tokens()->delete();

            return $target;
        });
    }

    /**
     * Reactivar ocupa una plaza del plan. Si el usuario aún no creó su contraseña, se le reenvía la invitación.
     */
    public function activate(User $target): User
    {
        $activated = DB::transaction(function () use ($target): bool {
            $tenant = $this->lock->acquire();

            if ($target->refresh()->active) {
                return false;
            }

            $this->limits->assertCanAdd($tenant, 'users');
            $target->forceFill(['active' => true])->save();

            return true;
        });

        if ($activated && ! $target->hasPassword()) {
            $this->passwordLinks->sendSetPasswordLink($target);
        }

        return $target;
    }

    /**
     * Borrado lógico: el email queda libre para cualquier cuenta. Sus archivos se conservan hasta la purga del cliente.
     */
    public function delete(User $target, User $actor): void
    {
        $this->assertNotSelf($target, $actor, 'No puedes eliminar tu propio usuario.');

        DB::transaction(function () use ($target): void {
            $this->lock->acquire();

            if ($target->refresh()->trashed()) {
                return;
            }

            $this->assertNotLastOwner($target);
            $this->assertNotDriving($target);
            // Sus borradores (también los de la papelera) quedan sin conductor; los cerrados conservan quién los repartió.
            Shipment::withTrashed()->where('driver_id', $target->id)->where('status', Shipment::STATUS_DRAFT)->update(['driver_id' => null]);

            $target->tokens()->delete();
            $target->syncRoles([]);
            $target->pharmacies()->detach();
            $target->centers()->detach();
            // Un enlace pendiente no debe servir para quien reciba este email en otra cuenta.
            DB::table('password_set_tokens')->where('email', $target->email)->delete();
            DB::table('password_reset_tokens')->where('email', $target->email)->delete();
            $target->forceFill(['email' => "deleted+{$target->id}@gesfar.invalid", 'active' => false])->save();
            $target->delete();
        });
    }

    public function resendInvite(User $target): void
    {
        if ($target->hasPassword()) {
            throw new ApiException(ErrorCode::ValidationFailed, 'Este usuario ya ha creado su contraseña.', 422);
        }

        if (! $target->active) {
            throw new ApiException(ErrorCode::ValidationFailed, 'El usuario está desactivado. Reactívalo para enviarle la invitación.', 422);
        }

        // Se cuenta por usuario y solo tras autorizar: alguien de otra cuenta (404) no puede agotar el cupo.
        $key = 'resend-invite:'.$target->id;

        if (RateLimiter::tooManyAttempts($key, 3)) {
            throw new ApiException(ErrorCode::TooManyRequests, 'Ya se han enviado 3 invitaciones a este usuario en la última hora. Inténtalo más tarde.', 429);
        }

        RateLimiter::hit($key, 3600);
        $this->passwordLinks->sendSetPasswordLink($target);
    }

    /**
     * En el alta, el email de un usuario desactivado de la misma cuenta da 409 para ofrecer reactivarlo.
     * Solo si quien da el alta puede ver a ese usuario. En cualquier otro caso (otra cuenta, usuario activo,
     * super-administrador, usuario fuera de su alcance, edición) da 422 sin decir de quién es.
     */
    private function assertEmailAvailable(string $email, ?User $except, User $actor): void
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
            && ! $existing->active
            && User::query()->visibleTo($actor)->whereKey($existing->id)->exists();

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

    private function assertNotSelf(User $target, User $actor, string $message): void
    {
        if ($target->is($actor)) {
            throw new ApiException(ErrorCode::ValidationFailed, $message, 422);
        }
    }

    /**
     * Un conductor con albaranes pendientes o en ruta no se borra ni se desactiva (hito 5, §2). Se llama con el cliente
     * bloqueado (TenantLock): publicar y reasignar albaranes también lo bloquean.
     */
    private function assertNotDriving(User $target): void
    {
        $count = Shipment::query()->where('driver_id', $target->id)->whereIn('status', Shipment::DRIVING_STATUSES)->count();

        if ($count === 0) {
            return;
        }

        throw new ApiException(ErrorCode::ResourceInUse, $count === 1
            ? 'Es el conductor de 1 albarán pendiente o en ruta. Reasígnalo antes.'
            : "Es el conductor de {$count} albaranes pendientes o en ruta. Reasígnalos antes.", 409);
    }

    /**
     * Se llama con el cliente bloqueado (TenantLock): dos cambios simultáneos no pueden dejar la cuenta sin Titular.
     */
    private function assertNotLastOwner(User $target): void
    {
        if (! $target->active || ! $target->isOwner()) {
            return;
        }

        $activeOwners = User::query()->inCurrentTenant()->where('active', true)->role(BaseRole::OWNER)->count();

        if ($activeOwners <= 1) {
            throw new ApiException(ErrorCode::LastOwner, 'La cuenta debe tener al menos un Titular activo.', 422);
        }
    }
}
