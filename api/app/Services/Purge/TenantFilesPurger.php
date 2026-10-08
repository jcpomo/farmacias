<?php

declare(strict_types=1);

namespace App\Services\Purge;

use App\Services\Files\FileStorage;
use Illuminate\Support\Facades\Storage;

final class TenantFilesPurger
{
    public function purge(int $tenantId): void
    {
        Storage::disk(FileStorage::DISK)->deleteDirectory("tenants/{$tenantId}");
    }
}
