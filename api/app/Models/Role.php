<?php

declare(strict_types=1);

namespace App\Models;

use LogicException;
use Spatie\Permission\Models\Role as SpatieRole;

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
}
