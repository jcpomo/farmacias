<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\Platform\TenantProvisioningService;
use App\Support\Permissions\PermissionCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

class LocalDemoSeeder extends Seeder
{
    public function run(PermissionCatalog $catalog, TenantProvisioningService $provisioning): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('LocalDemoSeeder solo puede ejecutarse en local.');
        }

        $catalog->sync();

        $provisioning->provision([
            'tenant' => ['name' => 'Farmacia Demo', 'contact_email' => 'demo@gesfar.test'],
            'pharmacy' => ['name' => 'Farmacia Demo Centro', 'city' => 'Valencia', 'province' => 'Valencia'],
            'owner' => ['name' => 'Titular', 'last_name' => 'Demo', 'email' => 'titular@gesfar.test'],
            'plan' => ['pharmacies' => 2, 'centers' => 2, 'users' => 5],
            'mode' => 'trial',
        ]);

        $this->command->info('Cliente demo creado. El enlace para crear la contraseña de titular@gesfar.test está en storage/logs/laravel.log (MAIL_MAILER=log).');
    }
}
