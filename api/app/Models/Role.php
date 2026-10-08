<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use LogicException;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

/**
 * @property int|null $team_id
 * @property bool $is_protected
 * @property bool $is_base
 */
class Role extends SpatieRole
{
    protected static function booted(): void
    {
        $guard = static function (self $role): void {
            if ($role->getAttribute('team_id') === null) {
                throw new LogicException('Un rol debe pertenecer a un cliente (team_id obligatorio).');
            }
        };

        static::creating($guard);
        static::updating($guard);
    }

    protected function casts(): array
    {
        return ['is_protected' => 'boolean', 'is_base' => 'boolean'];
    }

    /**
     * Los roles no usan BelongsToTenant (Spatie los separa por team_id): este scope filtra por el cliente actual.
     *
     * @param  Builder<Role>  $query
     */
    public function scopeInCurrentTenant(Builder $query): void
    {
        $query->where($this->qualifyColumn('team_id'), app(TenantContext::class)->id());
    }

    /**
     * El binding de rutas solo encuentra roles del cliente actual: los de otro cliente responden 404.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return $this->newQuery()->inCurrentTenant()->where($field ?? $this->getRouteKeyName(), $value)->first();
    }

    /**
     * Spatie deduce el modelo del guard por defecto, que auth:sanctum cambia a «sanctum» (sin proveedor):
     * con withCount('users') la relación fallaba. Los usuarios son siempre App\Models\User.
     *
     * @return MorphToMany<User, $this>
     */
    public function users(): MorphToMany
    {
        return $this->morphedByMany(
            User::class,
            'model',
            config('permission.table_names.model_has_roles'),
            app(PermissionRegistrar::class)->pivotRole,
            config('permission.column_names.model_morph_key'),
        );
    }
}
