<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class PruneNotifications extends Command
{
    protected $signature = 'gesfar:prune-notifications';

    protected $description = 'Borra los avisos leídos y los antiguos de la campana según los plazos de config/gesfar/notifications.php';

    public function handle(TenantContext $context): int
    {
        $readBefore = now()->subDays((int) config('gesfar.notifications.prune_read_after_days'));
        $allBefore = now()->subDays((int) config('gesfar.notifications.prune_all_after_days'));
        $deleted = 0;
        $failed = 0;

        Tenant::query()->eachById(function (Tenant $tenant) use ($context, $readBefore, $allBefore, &$deleted, &$failed): void {
            try {
                $deleted += $context->runAs($tenant, fn (): int => (int) Notification::query()
                    ->where(fn (Builder $query) => $query
                        ->where('created_at', '<', $allBefore)
                        ->orWhere(fn (Builder $read) => $read->whereNotNull('read_at')->where('created_at', '<', $readBefore)))
                    ->delete());
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $this->error("Error al limpiar los avisos del cliente {$tenant->id}: {$e->getMessage()}");
            }
        });

        $this->info("{$deleted} avisos borrados.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
