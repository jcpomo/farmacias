<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Export\ExportFailed;
use App\Services\Export\TenantExporter;
use Illuminate\Console\Command;

/**
 * Exportación de un cliente (hito 7, §4.4): portabilidad del RGPD o copia previa a un borrado. Procedimiento en
 * docs/superpowers/runbooks/recuperar-cliente.md (plan 7B).
 */
class ExportTenant extends Command
{
    protected $signature = 'gesfar:export-tenant
        {tenant : id del cliente}
        {--output= : carpeta local donde dejar el archivo (por defecto, exports/ del disco de copias)}
        {--recipient= : clave pública de age (por defecto, EXPORT_AGE_RECIPIENT)}';

    protected $description = 'Exporta todos los datos y archivos de un cliente en un ZIP cifrado con age';

    public function handle(TenantExporter $exporter): int
    {
        $id = (string) $this->argument('tenant');
        $tenant = ctype_digit($id) ? Tenant::query()->find((int) $id) : null;

        if ($tenant === null) {
            $this->error("No existe el cliente {$id}.");

            return self::FAILURE;
        }

        $output = $this->option('output');
        $recipient = $this->option('recipient');

        try {
            $location = $exporter->export(
                $tenant,
                is_string($output) && $output !== '' ? $output : null,
                is_string($recipient) && $recipient !== '' ? $recipient : null,
            );
        } catch (ExportFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Exportación cifrada del cliente {$tenant->id} guardada en {$location}.");

        return self::SUCCESS;
    }
}
