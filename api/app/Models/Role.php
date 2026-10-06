<?php

declare(strict_types=1);

namespace App\Models;

use Spatie\Permission\Models\Role as SpatieRole;

class Role extends SpatieRole
{
    protected function casts(): array
    {
        return ['is_protected' => 'boolean', 'is_base' => 'boolean'];
    }
}
