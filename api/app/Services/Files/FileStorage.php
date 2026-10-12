<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

final class FileStorage
{
    public const DISK = 'files';

    /**
     * Los formatos ofimáticos son contenedores zip y finfo puede detectarlos como `application/zip`:
     * en ese caso se confía en la extensión del cliente, pero solo para estas cuatro.
     */
    public const OFFICE_MIMES = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
    ];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * MIME efectivo del archivo subido: el detectado por contenido, o el ofimático si es un zip con extensión ofimática.
     */
    public static function detectMime(UploadedFile $upload): string
    {
        $mime = (string) $upload->getMimeType();

        return $mime === 'application/zip'
            ? (self::OFFICE_MIMES[self::clientExtension($upload)] ?? $mime)
            : $mime;
    }

    private static function clientExtension(UploadedFile $upload): string
    {
        return strtolower(pathinfo($upload->getClientOriginalName(), PATHINFO_EXTENSION));
    }

    /**
     * Ruta: tenants/{tenant_id}/{tabla del dueño}/{id del dueño}/{uuid}.{ext}. La extensión sale del contenido, no del nombre.
     */
    public function store(Pharmacy|User|Center|Shipment|Incident|IncidentComment $owner, UploadedFile $upload, string $category, ?User $uploader): File
    {
        $directory = sprintf('tenants/%d/%s/%d', $this->context->id(), $owner->getTable(), $owner->id);
        $mime = self::detectMime($upload);
        $extension = self::extensionFor($upload, $mime);
        $name = Str::uuid()->toString().'.'.$extension;
        $path = $directory.'/'.$name;

        $this->disk()->putFileAs($directory, $upload, $name);

        try {
            return $owner->files()->create([
                'category' => $category,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => self::cleanName($upload->getClientOriginalName()),
                'mime' => $mime,
                'size' => (int) $upload->getSize(),
                'uploaded_by' => $uploader?->id,
            ]);
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }
    }

    /**
     * Guarda un contenido ya en memoria (la firma PNG decodificada) con la misma ruta y fila que store().
     * La extensión y el MIME los fija quien llama, que ya ha validado el contenido.
     */
    public function storeContents(
        Pharmacy|User|Center|Shipment $owner,
        string $contents,
        string $originalName,
        string $mime,
        string $extension,
        string $category,
        ?User $uploader,
    ): File {
        $path = sprintf('tenants/%d/%s/%d/%s.%s', $this->context->id(), $owner->getTable(), $owner->id, Str::uuid()->toString(), $extension);

        $this->disk()->put($path, $contents);

        try {
            return $owner->files()->create([
                'category' => $category,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => self::cleanName($originalName),
                'mime' => $mime,
                'size' => strlen($contents),
                'uploaded_by' => $uploader?->id,
            ]);
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }
    }

    /**
     * Sube un fichero ANTES de la transacción que creará su fila (hito 6B, §3.5). La ruta no depende del id del dueño,
     * que aún puede no existir: tenants/{tenant_id}/{area}/{uuid}.{ext} (la extensión, por el contenido). La fila la crea
     * attach() dentro de la transacción; si la transacción falla, quien llama borra el fichero con discard().
     */
    public function put(string $area, UploadedFile $upload): PendingUpload
    {
        $directory = sprintf('tenants/%d/%s', $this->context->id(), $area);
        $mime = self::detectMime($upload);
        $name = Str::uuid()->toString().'.'.self::extensionFor($upload, $mime);

        $this->disk()->putFileAs($directory, $upload, $name);

        return new PendingUpload($directory.'/'.$name, self::cleanName($upload->getClientOriginalName()), $mime, (int) $upload->getSize());
    }

    /**
     * Fila de un fichero ya subido con put(), colgada de su dueño. Se llama dentro de la transacción.
     */
    public function attach(Pharmacy|User|Center|Shipment|Incident|IncidentComment $owner, PendingUpload $pending, string $category, ?User $uploader): File
    {
        return $owner->files()->create([
            'category' => $category,
            'disk' => self::DISK,
            'path' => $pending->path,
            'original_name' => $pending->originalName,
            'mime' => $pending->mime,
            'size' => $pending->size,
            'uploaded_by' => $uploader?->id,
        ]);
    }

    /**
     * Borra del disco ficheros subidos con put() cuya fila no llegó a confirmarse.
     *
     * @param  iterable<PendingUpload>  $pending
     */
    public function discard(iterable $pending): void
    {
        foreach ($pending as $upload) {
            $this->disk()->delete($upload->path);
        }
    }

    public function delete(File $file): void
    {
        $file->delete();
        $this->disk($file->disk)->delete($file->path);
    }

    /**
     * Un único avatar por usuario o centro: guarda el nuevo y después borra los anteriores (filas y ficheros).
     * Sin $uploader, lo sube el propio usuario (perfil); la foto de un centro la sube quien edita el centro.
     */
    public function replaceAvatar(User|Center $owner, UploadedFile $upload, ?User $uploader = null): File
    {
        $previous = $owner->files()->where('category', File::CATEGORY_AVATAR)->get();
        $avatar = $this->store($owner, $upload, File::CATEGORY_AVATAR, $uploader ?? ($owner instanceof User ? $owner : null));

        foreach ($previous as $file) {
            $this->delete($file);
        }

        return $avatar;
    }

    public function deleteAvatar(User|Center $owner): void
    {
        foreach ($owner->files()->where('category', File::CATEGORY_AVATAR)->get() as $file) {
            $this->delete($file);
        }
    }

    /**
     * URL firmada de corta duración: `temporaryUrl` en S3 y ruta firmada de Laravel en local.
     *
     * @return array{url: string, expires_at: string}
     */
    public function temporaryUrl(File $file): array
    {
        $expiresAt = now()->addMinutes((int) config('gesfar.files.url_ttl_minutes'));
        $url = $this->disk($file->disk)->temporaryUrl($file->path, $expiresAt, [
            'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_INLINE,
                $file->original_name,
                self::asciiName($file->original_name),
            ),
        ]);

        return ['url' => $url, 'expires_at' => $expiresAt->toIso8601String()];
    }

    private function disk(string $name = self::DISK): FilesystemAdapter
    {
        return Storage::disk($name);
    }

    private static function extensionFor(UploadedFile $upload, string $mime): string
    {
        return array_search($mime, self::OFFICE_MIMES, true) ?: ($upload->guessExtension() ?? 'bin');
    }

    private static function cleanName(string $name): string
    {
        $name = trim(str_replace(['/', '\\'], '-', $name));

        return Str::limit($name === '' ? 'archivo' : $name, 255, '');
    }

    private static function asciiName(string $name): string
    {
        $ascii = trim(str_replace(['/', '\\', '%'], '-', Str::ascii($name)));

        return $ascii === '' ? 'archivo' : $ascii;
    }
}
