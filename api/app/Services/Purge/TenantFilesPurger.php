<?php

declare(strict_types=1);

namespace App\Services\Purge;

use Illuminate\Support\Facades\Storage;

final class TenantFilesPurger
{
    public function purge(int $tenantId): void
    {
        Storage::disk((string) config('gesfar.app.files_disk'))->deleteDirectory("tenants/{$tenantId}");
    }
}
