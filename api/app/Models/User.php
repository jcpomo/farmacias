<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasFiles;
use App\Notifications\ResetPasswordNotification;
use App\Support\Permissions\BaseRole;
use App\Support\Tenancy\TenantContext;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property Carbon|null $password_set_at
 * @property Carbon|null $last_login_at
 * @property array<string, bool>|null $notification_preferences
 * @property string|null $two_factor_secret
 * @property list<string>|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property int|null $two_factor_last_timestep
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasFiles;
    use HasRoles;
    use Notifiable;
    use SoftDeletes;

    protected string $guard_name = 'web';

    /**
     * `active`, `tenant_id`, `password`, `password_set_at` y las columnas `two_factor_*` se asignan con forceFill desde
     * los servicios, nunca en bloque.
     */
    protected $fillable = ['name', 'last_name', 'email', 'dni', 'phone', 'address', 'city', 'province', 'zip_code'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_set_at' => 'datetime',
            'password' => 'hashed',
            'active' => 'boolean',
            'is_superadmin' => 'boolean',
            'notification_preferences' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_timestep' => 'integer',
        ];
    }

    /**
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => Str::lower(trim($value)));
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsToMany<Pharmacy, $this>
     */
    public function pharmacies(): BelongsToMany
    {
        return $this->belongsToMany(Pharmacy::class)->withTimestamps();
    }

    /**
     * Centros asignados como técnico (center_user).
     *
     * @return BelongsToMany<Center, $this>
     */
    public function centers(): BelongsToMany
    {
        return $this->belongsToMany(Center::class, 'center_user')->withTimestamps();
    }

    /**
     * Un único avatar por usuario (FileStorage::replaceAvatar borra el anterior).
     *
     * @return MorphOne<File, $this>
     */
    public function avatar(): MorphOne
    {
        return $this->morphOne(File::class, 'fileable')->where('category', File::CATEGORY_AVATAR);
    }

    /**
     * Avisos de la campana con el modelo propio (BelongsToTenant). Sustituye al de HasDatabaseNotifications: lo usan
     * el canal database, unreadNotifications() y readNotifications().
     *
     * @return MorphMany<Notification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(Notification::class, 'notifiable')->latest();
    }

    public function hasAllPharmacies(): bool
    {
        return $this->checkPermissionTo('pharmacies.access_all');
    }

    public function isOwner(): bool
    {
        return $this->hasRole(BaseRole::OWNER);
    }

    public function hasPassword(): bool
    {
        return $this->password_set_at !== null;
    }

    /**
     * Verificación en dos pasos confirmada (hito 7, §4.1): un secreto generado pero sin confirmar no cuenta.
     */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeInCurrentTenant(Builder $query): void
    {
        $query->where($this->qualifyColumn('tenant_id'), app(TenantContext::class)->id());
    }

    /**
     * Visibilidad de usuarios (§2 del hito 3): con pharmacies.access_all, todos los del cliente; si no, uno mismo
     * y quienes comparten al menos una farmacia con él.
     *
     * @param  Builder<User>  $query
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $this->scopeInCurrentTenant($query);

        if ($viewer->hasAllPharmacies()) {
            return;
        }

        $sharedPharmacies = DB::table('pharmacy_user')->where('user_id', $viewer->id)->select('pharmacy_id');
        $colleagues = DB::table('pharmacy_user')->whereIn('pharmacy_id', $sharedPharmacies)->select('user_id');

        $query->where(fn (Builder $q) => $q->whereKey($viewer->id)->orWhereIn($this->qualifyColumn('id'), $colleagues));
    }

    /**
     * User no lleva el scope global de cliente (el login busca por email): el binding de rutas filtra aquí.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return $this->newQuery()->inCurrentTenant()->where($field ?? $this->getRouteKeyName(), $value)->first();
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
