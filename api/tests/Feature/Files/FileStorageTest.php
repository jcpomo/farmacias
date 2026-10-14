<?php

declare(strict_types=1);

use App\Http\Requests\Files\StoreFileRequest;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Permissions\BaseRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * @return array{0: Tenant, 1: User, 2: Pharmacy}
 */
function storageScenario(): array
{
    $tenant = makeTenant();

    return [$tenant, makeTenantUser($tenant, role: BaseRole::OWNER), inTenant($tenant, fn () => Pharmacy::factory()->create())];
}

it('guarda el fichero en el disco privado con la ruta del cliente y registra la fila', function () {
    [$tenant, $owner, $pharmacy] = storageScenario();

    $file = inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload('Contrato 2026.pdf'), File::CATEGORY_DOCUMENT, $owner));

    expect($file->tenant_id)->toBe($tenant->id)
        ->and($file->fileable_type)->toBe(Pharmacy::class)
        ->and($file->fileable_id)->toBe($pharmacy->id)
        ->and($file->category)->toBe('document')
        ->and($file->disk)->toBe('files')
        ->and($file->original_name)->toBe('Contrato 2026.pdf')
        ->and($file->mime)->toBe('application/pdf')
        ->and($file->size)->toBeGreaterThan(0)
        ->and($file->uploaded_by)->toBe($owner->id)
        ->and($file->path)->toMatch("#^tenants/{$tenant->id}/pharmacies/{$pharmacy->id}/[0-9a-f-]{36}\\.pdf$#");
    Storage::disk('files')->assertExists($file->path);
});

it('genera una URL temporal que caduca a los 5 minutos', function () {
    $this->freezeTime();
    [$tenant, $owner, $pharmacy] = storageScenario();
    $file = inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));

    $result = app(FileStorage::class)->temporaryUrl($file);

    expect($result['url'])->toContain($file->path)
        ->and($result['expires_at'])->toBe(now()->addMinutes(5)->toIso8601String());
});

it('borra la fila y el fichero', function () {
    [$tenant, $owner, $pharmacy] = storageScenario();
    $file = inTenant($tenant, fn () => app(FileStorage::class)->store($pharmacy, pdfUpload(), File::CATEGORY_DOCUMENT, $owner));

    inTenant($tenant, fn () => app(FileStorage::class)->delete($file));

    Storage::disk('files')->assertMissing($file->path);
    expect(inTenant($tenant, fn () => File::query()->count()))->toBe(0);
});

it('valida el tipo por el contenido real y no por la extensión', function () {
    $rules = (new StoreFileRequest)->rules();

    expect(Validator::make(['file' => pdfUpload()], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['file' => UploadedFile::fake()->image('foto.png')], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['file' => uploadWithContent('factura.pdf', 'texto plano que no es un PDF')], $rules)->passes())->toBeFalse()
        ->and(Validator::make(['file' => uploadWithContent('informe.pdf', "<?php echo 'hola';")], $rules)->passes())->toBeFalse();
});

it('rechaza ficheros que superan el tamaño máximo configurado', function () {
    config(['gesfar.files.max_kb' => 1]);
    $big = uploadWithContent('grande.pdf', "%PDF-1.4\n".str_repeat('0', 4096)."\n%%EOF\n");

    expect(Validator::make(['file' => $big], (new StoreFileRequest)->rules())->errors()->keys())->toBe(['file']);
});

it('en local la URL firmada sirve el fichero y una URL manipulada no', function () {
    config(['filesystems.disks.files.root' => storage_path('framework/testing/disks/files-served')]);
    Storage::forgetDisk('files');
    Storage::disk('files')->put('tenants/1/prueba.txt', 'contenido');

    $url = Storage::disk('files')->temporaryUrl('tenants/1/prueba.txt', now()->addMinutes(5));

    $this->get($url)->assertOk();
    $this->get($url.'0')->assertForbidden();

    Storage::disk('files')->deleteDirectory('tenants');
});

it('los discos S3 de archivos y exportaciones envían la ACL bucket-owner-full-control', function () {
    $previous = ['FILES_DISK' => getenv('FILES_DISK'), 'EXPORTS_DISK' => getenv('EXPORTS_DISK')];
    putenv('FILES_DISK=s3');
    putenv('EXPORTS_DISK=s3');
    $_ENV['FILES_DISK'] = $_SERVER['FILES_DISK'] = 's3';
    $_ENV['EXPORTS_DISK'] = $_SERVER['EXPORTS_DISK'] = 's3';

    try {
        $disks = (require config_path('filesystems.php'))['disks'];
    } finally {
        foreach ($previous as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv("{$name}={$value}");
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }
    }

    foreach (['files', 'exports'] as $disk) {
        expect($disks[$disk]['driver'])->toBe('s3')
            ->and($disks[$disk]['options'] ?? null)->toBe(['ACL' => 'bucket-owner-full-control']);
    }
});
