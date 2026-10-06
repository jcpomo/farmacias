<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Permissions\PermissionCatalog;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    protected $signature = 'gesfar:sync-permissions';

    protected $description = 'Sincroniza el catálogo de permisos con la base de datos y actualiza los roles protegidos';

    public function handle(PermissionCatalog $catalog): int
    {
        $catalog->sync();
        $this->info(count($catalog->all()).' permisos sincronizados.');

        return self::SUCCESS;
    }
}
