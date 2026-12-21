<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ErrorReport;
use Illuminate\Console\Command;

class PruneErrorReports extends Command
{
    protected $signature = 'gesfar:prune-error-reports';

    protected $description = 'Borra los errores registrados que no se han visto en el plazo de config/gesfar/monitoring.php';

    public function handle(): int
    {
        $before = now()->subDays((int) config('gesfar.monitoring.retention_days'));
        $deleted = ErrorReport::query()->where('last_seen_at', '<', $before)->delete();

        $this->info("{$deleted} errores borrados.");

        return self::SUCCESS;
    }
}
