<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\PlatformEvent;
use App\Models\Tenant;
use App\Services\Audit\Audit;
use App\Services\Files\FileStorage;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToWriteFile;
use ZipArchive;

/**
 * Exportación completa de un cliente (hito 7, §4.4): un ZIP con un JSON por tabla (tables/{tabla}.json), los archivos
 * de su disco (files/{ruta}) y manifest.json, cifrado con la clave pública de age y guardado en exports/ del disco de
 * copias o en una carpeta local. Los campos cifrados salen en claro; contraseñas, secretos de la verificación en dos
 * pasos y hashes de tokens no salen. Se lee con DB::table (sin scopes) filtrando siempre por el cliente.
 */
final class TenantExporter
{
    /** Todas las tablas con tenant_id del esquema (ExportTenantTest lo comprueba contra information_schema). */
    public const TENANT_TABLES = [
        'pharmacies', 'users', 'demo_requests', 'tenant_consents', 'tenant_notices', 'subscriptions', 'files',
        'centers', 'center_invitations', 'tenant_sequences', 'shipments', 'shipment_items', 'shipment_temperature_logs',
        'shipment_signatures', 'shipment_status_history', 'shipment_locations', 'notifications', 'incidents',
        'incident_comments', 'incident_mentions', 'audit_logs',
    ];

    /** Columnas que nunca salen: secretos, no datos del cliente. */
    public const OMITTED_COLUMNS = [
        'users' => ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'],
        'center_invitations' => ['token_hash'],
    ];

    /** Columnas con cast `encrypted` en su modelo: se exportan descifradas. */
    public const ENCRYPTED_COLUMNS = [
        'incidents' => ['description', 'resolution_notes'],
        'incident_comments' => ['body'],
    ];

    public const ARCHIVE_PREFIX = 'exports/';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return string dónde ha quedado: la ruta local (con $outputDirectory) o «{disco}:exports/…»
     *
     * @throws ExportFailed
     */
    public function export(Tenant $tenant, ?string $outputDirectory = null, ?string $recipient = null): string
    {
        $recipient = $this->recipient($recipient);
        $workDir = rtrim(sys_get_temp_dir(), '/').'/gesfar-export-'.Str::uuid()->toString();

        try {
            // Datos de clientes en claro en un directorio compartido: solo el usuario del proceso (0700 / 0600),
            // explícito en cada carpeta y archivo (sin tocar el umask del proceso).
            File::ensureDirectoryExists($workDir.'/tables', 0700);
            chmod($workDir, 0700);
            chmod($workDir.'/tables', 0700);
            $zipPath = $this->buildZip($tenant, $workDir);
            $name = sprintf('tenant-%d-%s-%s.zip.age', $tenant->id, now()->format('Ymd-His'), Str::lower(Str::random(6)));
            $encrypted = $workDir.'/'.$name;
            $this->encrypt($zipPath, $encrypted, $recipient);
            $location = $this->store($encrypted, $name, $outputDirectory);

            $this->context->runAs($tenant, fn () => Audit::record('tenant.exported', $tenant, [], null, null, Audit::SYSTEM_ACTOR));
            // La auditoría del cliente se borra con él al purgarlo: este registro de plataforma sobrevive.
            PlatformEvent::query()->create(['type' => 'tenant_exported', 'payload' => ['tenant_id' => $tenant->id, 'location' => $location]]);

            return $location;
        } finally {
            File::deleteDirectory($workDir);
        }
    }

    private function recipient(?string $recipient): string
    {
        $recipient ??= config('gesfar.export.age_recipient');

        if (! is_string($recipient) || preg_match('/^age1[02-9ac-hj-np-z]{58}$/', $recipient) !== 1) {
            throw new ExportFailed('Falta la clave pública de age (--recipient o EXPORT_AGE_RECIPIENT) o no es válida.');
        }

        return $recipient;
    }

    private function buildZip(Tenant $tenant, string $workDir): string
    {
        $zipPath = $workDir.'/export.zip';
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new ExportFailed('No se ha podido crear el ZIP de la exportación.');
        }

        $counts = [];

        foreach ($this->queries($tenant->id) as $table => $query) {
            $file = "{$workDir}/tables/{$table}.json";
            $counts[$table] = $this->writeTable($table, $query, $file);
            if (! $zip->addFile($file, "tables/{$table}.json")) {
                throw new ExportFailed("No se ha podido añadir {$table}.json al ZIP.");
            }
        }

        [$files, $missing] = $this->addFiles($tenant->id, $zip, $workDir);

        $manifest = $zip->addFromString('manifest.json', json_encode([
            'format' => 1,
            'tenant_id' => $tenant->id,
            'tenant_name' => $tenant->name,
            'exported_at' => now()->toIso8601String(),
            'tables' => $counts,
            'files' => $files,
            'missing_files' => $missing,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if (! $manifest) {
            throw new ExportFailed('No se ha podido añadir el manifiesto al ZIP.');
        }

        if ($zip->close() !== true) {
            throw new ExportFailed('No se ha podido cerrar el ZIP de la exportación.');
        }

        chmod($zipPath, 0600);

        return $zipPath;
    }

    /**
     * La fila del cliente, sus tablas con tenant_id y las que cuelgan de él sin esa columna (roles y pivotes).
     *
     * @return array<string, Builder>
     */
    private function queries(int $tenantId): array
    {
        $centers = DB::table('centers')->where('tenant_id', $tenantId)->select('id');
        $pharmacies = DB::table('pharmacies')->where('tenant_id', $tenantId)->select('id');
        $roles = DB::table('roles')->where('team_id', $tenantId)->select('id');
        $subscriptions = DB::table('subscriptions')->where('tenant_id', $tenantId)->select('id');

        $queries = ['tenants' => DB::table('tenants')->where('id', $tenantId)];

        foreach (self::TENANT_TABLES as $table) {
            $queries[$table] = DB::table($table)->where('tenant_id', $tenantId);
        }

        return $queries + [
            'roles' => DB::table('roles')->where('team_id', $tenantId),
            'role_has_permissions' => DB::table('role_has_permissions')->whereIn('role_id', $roles),
            // Catálogo global: da nombre a los permission_id de los roles.
            'permissions' => DB::table('permissions'),
            'model_has_roles' => DB::table('model_has_roles')->where('team_id', $tenantId),
            'model_has_permissions' => DB::table('model_has_permissions')->where('team_id', $tenantId),
            'pharmacy_user' => DB::table('pharmacy_user')->whereIn('pharmacy_id', $pharmacies),
            'center_user' => DB::table('center_user')->whereIn('center_id', $centers),
            'center_pharmacy' => DB::table('center_pharmacy')->whereIn('center_id', $centers),
            'subscription_items' => DB::table('subscription_items')->whereIn('subscription_id', $subscriptions),
        ];
    }

    private function writeTable(string $table, Builder $query, string $path): int
    {
        $handle = fopen($path, 'wb');

        if ($handle === false) {
            throw new ExportFailed("No se ha podido escribir {$table}.json.");
        }

        $count = 0;
        $write = function (string $data) use ($handle, $table): void {
            if (fwrite($handle, $data) !== strlen($data)) {
                throw new ExportFailed("No se ha podido escribir {$table}.json.");
            }
        };

        try {
            $write('[');

            // Por bloques de id (consultas cortas): cursor() carga todo el resultado en memoria con el driver de MySQL.
            foreach ($this->rows($query) as $row) {
                $json = json_encode(
                    $this->presentRow($table, (array) $row),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
                );
                $write(($count === 0 ? "\n" : ",\n").$json);
                $count++;
            }

            $write("\n]\n");
        } finally {
            $closed = fclose($handle);
        }

        if (! $closed || ! chmod($path, 0600)) {
            throw new ExportFailed("No se ha podido escribir {$table}.json.");
        }

        return $count;
    }

    /**
     * Filas de la consulta por bloques de 500, ordenadas por `id` (entero o UUID).
     * Las tablas sin `id` (pivotes) se leen enteras: son de claves y pequeñas.
     *
     * @return iterable<object>
     */
    private function rows(Builder $query): iterable
    {
        $table = $query->from;

        if (! is_string($table) || ! Schema::hasColumn($table, 'id')) {
            yield from $query->get();

            return;
        }

        $last = null;

        while (true) {
            $chunk = (clone $query)
                ->when($last !== null, fn (Builder $q) => $q->where($table.'.id', '>', $last))
                ->orderBy($table.'.id')
                ->limit(500)
                ->get();

            if ($chunk->isEmpty()) {
                return;
            }

            yield from $chunk;
            $last = $chunk->last()->id;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function presentRow(string $table, array $row): array
    {
        foreach (self::OMITTED_COLUMNS[$table] ?? [] as $column) {
            unset($row[$column]);
        }

        foreach (self::ENCRYPTED_COLUMNS[$table] ?? [] as $column) {
            if (is_string($row[$column] ?? null)) {
                try {
                    $row[$column] = Crypt::decryptString($row[$column]);
                } catch (DecryptException $e) {
                    throw new ExportFailed("No se ha podido descifrar {$table}.{$column} (¿APP_KEY distinta?).", previous: $e);
                }
            }
        }

        return $row;
    }

    /**
     * Copia al ZIP cada archivo del cliente (filas de `files`) con su ruta del disco. Uno que ya no está en el disco no
     * para la exportación: queda en missing_files del manifiesto.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function addFiles(int $tenantId, ZipArchive $zip, string $workDir): array
    {
        $disk = Storage::disk(FileStorage::DISK);
        $count = 0;
        $missing = [];

        foreach (DB::table('files')->where('tenant_id', $tenantId)->orderBy('id')->get(['id', 'path']) as $file) {
            $path = (string) $file->path;

            if (! $disk->exists($path)) {
                $missing[] = $path;

                continue;
            }

            $local = "{$workDir}/files/{$file->id}";
            File::ensureDirectoryExists(dirname($local), 0700);
            $in = $disk->readStream($path);
            $out = fopen($local, 'wb');

            if (! is_resource($in) || $out === false) {
                throw new ExportFailed("No se ha podido copiar el archivo {$path}.");
            }

            $copied = stream_copy_to_stream($in, $out);
            fclose($in);

            if ($copied === false || ! fclose($out) || ! chmod($local, 0600)) {
                throw new ExportFailed("No se ha podido copiar el archivo {$path}.");
            }
            if (! $zip->addFile($local, 'files/'.$path)) {
                throw new ExportFailed("No se ha podido añadir el archivo {$path} al ZIP.");
            }
            $count++;
        }

        return [$count, $missing];
    }

    private function encrypt(string $input, string $output, string $recipient): void
    {
        $result = Process::timeout((int) config('gesfar.export.timeout', 900))
            ->run([(string) config('gesfar.export.age_binary', 'age'), '--encrypt', '-r', $recipient, '-o', $output, $input]);

        if ($result->failed() || ! is_file($output)) {
            throw new ExportFailed('No se ha podido cifrar la exportación con age: '.trim($result->errorOutput()));
        }
    }

    private function store(string $encrypted, string $name, ?string $outputDirectory): string
    {
        if ($outputDirectory !== null) {
            File::ensureDirectoryExists($outputDirectory);
            $target = rtrim($outputDirectory, '/').'/'.$name;

            if (! @copy($encrypted, $target)) {
                File::delete($target);

                throw new ExportFailed("No se ha podido copiar la exportación a {$target}.");
            }

            return $target;
        }

        $disk = (string) config('gesfar.export.disk', 'exports');
        $stream = fopen($encrypted, 'rb');

        if ($stream === false) {
            throw new ExportFailed('No se ha podido leer la exportación cifrada.');
        }

        try {
            if (Storage::disk($disk)->writeStream(self::ARCHIVE_PREFIX.$name, $stream) === false) {
                throw new ExportFailed("No se ha podido guardar la exportación en el disco {$disk}.");
            }
        } catch (UnableToWriteFile $e) {
            throw new ExportFailed("No se ha podido guardar la exportación en el disco {$disk}: ".$e->getMessage(), previous: $e);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $disk.':'.self::ARCHIVE_PREFIX.$name;
    }
}
