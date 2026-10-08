<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Spatie\Permission\Models\Role as SpatieRole;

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
}
