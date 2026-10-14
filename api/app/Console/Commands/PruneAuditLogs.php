<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

class PruneAuditLogs extends Command
{
    protected $signature = 'gesfar:prune-audit';

    protected $description = 'Borra los registros de auditoría más antiguos que el plazo de config/gesfar/audit.php';

    public function handle(TenantContext $context): int
    {
        $before = now()->subDays((int) config('gesfar.audit.retention_days'));
        $deleted = 0;
        $failed = 0;

        Tenant::query()->eachById(function (Tenant $tenant) use ($context, $before, &$deleted, &$failed): void {
            try {
                // Borrado con consulta: el modelo impide borrar registros uno a uno.
                $deleted += $context->runAs($tenant, fn (): int => (int) AuditLog::query()->where('created_at', '<', $before)->delete());
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Error al limpiar la auditoría del cliente {$tenant->id}: {$e->getMessage()}");
            }
        });

        $this->info("{$deleted} registros de auditoría borrados.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
