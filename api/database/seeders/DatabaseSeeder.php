<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Support\Permissions\PermissionCatalog;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(PermissionCatalog $catalog): void
    {
        $catalog->sync();
    }
}
