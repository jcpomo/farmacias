<?php

declare(strict_types=1);

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\PlatformEvent;
use App\Models\User;
use App\Services\Export\TenantExporter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToWriteFile;
use Symfony\Component\Process\ExecutableFinder;

beforeEach(fn () => Storage::fake('exports'));

/** Abre la única exportación del disco exports (con el cifrado simulado es el ZIP tal cual). */
function exportOpenZip(): ZipArchive
{
    $files = Storage::disk('exports')->files('exports');
    expect($files)->toHaveCount(1);

    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('exports')->path($files[0])))->toBeTrue();

    return $zip;
}

/**
 * @return list<array<string, mixed>>
 */
function exportTable(ZipArchive $zip, string $table): array
{
    $json = $zip->getFromName("tables/{$table}.json");
    expect($json)->toBeString("Falta tables/{$table}.json");

    return json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);
}

it('exporta todas las tablas con tenant_id del esquema y ninguna fila de otro cliente', function () {
    fakeAgeEncryption();
    $victim = fullTenant();
    fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $victim->id])->assertSuccessful();
    $zip = exportOpenZip();

    $schemaTables = collect(DB::select(
        "select TABLE_NAME as name from information_schema.COLUMNS where TABLE_SCHEMA = ? and COLUMN_NAME = 'tenant_id'",
        [DB::getDatabaseName()],
    ))->pluck('name')->sort()->values()->all();

    expect(collect(TenantExporter::TENANT_TABLES)->sort()->values()->all())->toBe($schemaTables);

    foreach (TenantExporter::TENANT_TABLES as $table) {
        foreach (exportTable($zip, $table) as $row) {
            expect((int) $row['tenant_id'])->toBe($victim->id, "Fila de otro cliente en {$table}");
        }
    }

    foreach (tablesWith('team_id') as $table) {
        foreach (exportTable($zip, $table) as $row) {
            expect((int) $row['team_id'])->toBe($victim->id, "Fila de otro cliente en {$table}");
        }
    }

    $centers = DB::table('centers')->where('tenant_id', $victim->id)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    foreach (['center_user', 'center_pharmacy'] as $table) {
        foreach (exportTable($zip, $table) as $row) {
            expect(in_array((int) $row['center_id'], $centers, true))->toBeTrue("Fila de otro cliente en {$table}");
        }
    }

    expect(exportTable($zip, 'tenants'))->toHaveCount(1)
        ->and((int) exportTable($zip, 'tenants')[0]['id'])->toBe($victim->id)
        ->and(exportTable($zip, 'users'))->toHaveCount(1)
        ->and(exportTable($zip, 'shipments'))->toHaveCount(2)
        ->and(exportTable($zip, 'incidents'))->toHaveCount(1)
        ->and(exportTable($zip, 'center_user'))->toHaveCount(1)
        ->and(exportTable($zip, 'subscription_items'))->toBe([]);
});

it('descifra los campos cifrados y omite contraseñas, secretos de la verificación y hashes de tokens', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    enableTwoFactor(User::query()->where('tenant_id', $tenant->id)->firstOrFail());

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();
    $zip = exportOpenZip();

    [$incident, $comment] = inTenant($tenant, fn (): array => [Incident::query()->sole(), IncidentComment::query()->sole()]);
    $user = exportTable($zip, 'users')[0];

    expect(exportTable($zip, 'incidents')[0]['description'])->toBe($incident->description)
        ->and(exportTable($zip, 'incident_comments')[0]['body'])->toBe($comment->body)
        ->and($user)->toHaveKey('email')
        ->and($user)->not->toHaveKeys(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_timestep'])
        ->and(exportTable($zip, 'center_invitations')[0])->not->toHaveKey('token_hash');
});

it('descifra todas las columnas con cast encrypted de los modelos que no se omiten', function () {
    foreach (glob(app_path('Models/*.php')) ?: [] as $path) {
        $class = 'App\\Models\\'.basename($path, '.php');

        if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        $model = new $class;

        foreach ($model->getCasts() as $column => $cast) {
            if (str_starts_with((string) $cast, 'encrypted') && ! in_array($column, TenantExporter::OMITTED_COLUMNS[$model->getTable()] ?? [], true)) {
                expect(TenantExporter::ENCRYPTED_COLUMNS[$model->getTable()] ?? [])->toContain($column);
            }
        }
    }
});

it('incluye los archivos del cliente y un manifiesto, y anota los que faltan en el disco', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $files = DB::table('files')->where('tenant_id', $tenant->id)->orderBy('id')->get(['path']);
    $lost = (string) $files->last()->path;
    Storage::disk('files')->delete($lost);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();
    $zip = exportOpenZip();
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    foreach ($files->slice(0, -1) as $file) {
        expect($zip->locateName('files/'.$file->path))->not->toBeFalse();
    }

    expect($manifest['tenant_id'])->toBe($tenant->id)
        ->and($manifest['tenant_name'])->toBe($tenant->name)
        ->and($manifest['files'])->toBe($files->count() - 1)
        ->and($manifest['missing_files'])->toBe([$lost])
        ->and($manifest['tables']['users'])->toBe(1)
        ->and($zip->locateName('files/'.$lost))->toBeFalse();
});

it('cifra con la clave pública indicada y registra la exportación en la auditoría del cliente con autor Sistema', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $recipient = 'age1'.str_repeat('p', 58);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--recipient' => $recipient])
        ->expectsOutputToContain('exports:exports/tenant-'.$tenant->id.'-')
        ->assertSuccessful();

    Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
        && $process->command[0] === 'age'
        && $process->command[1] === '--encrypt'
        && $process->command[3] === $recipient);

    $log = auditEntries($tenant, 'tenant.exported');
    expect($log)->toHaveCount(1)
        ->and($log[0]->actor_id)->toBeNull()
        ->and($log[0]->actor_name)->toBe('Sistema')
        ->and($log[0]->subject_type)->toBe('tenant')
        ->and($log[0]->subject_id)->toBe($tenant->id)
        ->and($log[0]->subject_label)->toBe($tenant->name);
});

it('--output deja el archivo en una carpeta local y no en el disco de copias', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $dir = sys_get_temp_dir().'/gesfar-export-test-'.Str::random(8);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--output' => $dir])->assertSuccessful();

    expect(glob("{$dir}/tenant-{$tenant->id}-*.zip.age"))->toHaveCount(1)
        ->and(Storage::disk('exports')->allFiles())->toBe([]);

    File::deleteDirectory($dir);
});

it('sin clave pública de age falla sin cifrar, guardar ni auditar nada', function () {
    Process::fake();
    config(['gesfar.export.age_recipient' => null]);
    $tenant = fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])
        ->expectsOutputToContain('Falta la clave pública de age')
        ->assertFailed();

    Process::assertNothingRan();
    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(auditEntries($tenant, 'tenant.exported'))->toBe([]);
});

it('si age falla no guarda ni audita nada', function () {
    config(['gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);
    Process::fake(['*' => Process::result(errorOutput: 'age: error: unknown recipient type', exitCode: 1)]);
    $tenant = fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])
        ->expectsOutputToContain('No se ha podido cifrar')
        ->assertFailed();

    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(auditEntries($tenant, 'tenant.exported'))->toBe([]);
});

it('un cliente que no existe falla', function () {
    $this->artisan('gesfar:export-tenant', ['tenant' => 999999])->expectsOutputToContain('No existe el cliente 999999')->assertFailed();
});

it('la carpeta de trabajo y sus archivos en claro son solo del usuario del proceso', function () {
    $modes = [];
    config(['gesfar.export.age_recipient' => 'age1'.str_repeat('q', 58)]);
    Process::fake(['*age*' => function (PendingProcess $process) use (&$modes) {
        /** @var list<string> $command */
        $command = $process->command;
        $modes['zip'] = fileperms($command[6]) & 0777;
        $modes['dir'] = fileperms(dirname($command[6])) & 0777;
        $modes['tables'] = fileperms(dirname($command[6]).'/tables') & 0777;
        copy($command[6], $command[5]);

        return Process::result();
    }]);
    $tenant = fullTenant();
    $before = umask();
    $leftovers = glob(sys_get_temp_dir().'/gesfar-export-*');

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();

    expect($modes)->toBe(['zip' => 0600, 'dir' => 0700, 'tables' => 0700])
        ->and(umask())->toBe($before)
        ->and(glob(sys_get_temp_dir().'/gesfar-export-*'))->toBe($leftovers);
});

it('un campo cifrado que no se puede descifrar aborta la exportación sin guardar ni auditar', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    DB::table('incidents')->where('tenant_id', $tenant->id)->update(['description' => 'no-es-un-payload']);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])
        ->expectsOutputToContain('No se ha podido descifrar incidents.description')
        ->assertFailed();

    expect(Storage::disk('exports')->allFiles())->toBe([])
        ->and(auditEntries($tenant, 'tenant.exported'))->toBe([]);
});

it('dos exportaciones del mismo cliente en el mismo segundo no se pisan y quedan en el registro de plataforma', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $this->freezeTime();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();
    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])->assertSuccessful();

    expect(Storage::disk('exports')->files('exports'))->toHaveCount(2)
        ->and(PlatformEvent::query()->where('type', 'tenant_exported')->count())->toBe(2)
        ->and(PlatformEvent::query()->where('type', 'tenant_exported')->first()->payload['tenant_id'])->toBe($tenant->id);
});

it('si el disco de copias no guarda el archivo (false o excepción), falla sin auditar', function (Closure $behaviour) {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('writeStream')->andReturnUsing($behaviour);
    Storage::set('exports', $disk);

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id])
        ->expectsOutputToContain('No se ha podido guardar la exportación')
        ->assertFailed();

    expect(auditEntries($tenant, 'tenant.exported'))->toBe([])
        ->and(PlatformEvent::query()->where('type', 'tenant_exported')->count())->toBe(0);
})->with([
    'devuelve false' => [fn () => false],
    'UnableToWriteFile' => [fn () => throw UnableToWriteFile::atLocation('exports/x')],
]);

it('con --output, si la copia falla no deja un archivo parcial', function () {
    fakeAgeEncryption();
    $tenant = fullTenant();
    $dir = sys_get_temp_dir().'/gesfar-export-test-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    chmod($dir, 0500);

    try {
        $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--output' => $dir])->assertFailed();
        expect(glob("{$dir}/*"))->toBe([]);
    } finally {
        chmod($dir, 0700);
        File::deleteDirectory($dir);
    }
});

it('con age real, el archivo se descifra con la clave privada y contiene el manifiesto', function () {
    $dir = sys_get_temp_dir().'/gesfar-age-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    $key = "{$dir}/clave.txt";
    Process::run(['age-keygen', '-o', $key])->throw();
    $recipient = trim(Process::run(['age-keygen', '-y', $key])->throw()->output());
    $tenant = fullTenant();

    $this->artisan('gesfar:export-tenant', ['tenant' => $tenant->id, '--recipient' => $recipient, '--output' => $dir])->assertSuccessful();

    $encrypted = (glob("{$dir}/tenant-{$tenant->id}-*.zip.age") ?: [])[0];
    expect(file_get_contents($encrypted, length: 21))->toBe('age-encryption.org/v1');

    Process::run(['age', '--decrypt', '-i', $key, '-o', "{$dir}/export.zip", $encrypted])->throw();
    $zip = new ZipArchive;
    expect($zip->open("{$dir}/export.zip"))->toBeTrue()
        ->and(json_decode((string) $zip->getFromName('manifest.json'), true)['tenant_id'])->toBe($tenant->id);

    File::deleteDirectory($dir);
})->skip(fn () => (new ExecutableFinder)->find('age') === null || (new ExecutableFinder)->find('age-keygen') === null, 'age no está instalado (en CI sí).');
