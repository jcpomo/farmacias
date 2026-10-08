<?php

declare(strict_types=1);

namespace App\Services\Files;

use App\Models\File;
use App\Models\Pharmacy;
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

    public function __construct(private readonly TenantContext $context) {}

    /**
     * Ruta: tenants/{tenant_id}/{tabla del dueño}/{id del dueño}/{uuid}.{ext}. La extensión sale del contenido, no del nombre.
     */
    public function store(Pharmacy|User $owner, UploadedFile $upload, string $category, ?User $uploader): File
    {
        $directory = sprintf('tenants/%d/%s/%d', $this->context->id(), $owner->getTable(), $owner->id);
        $name = Str::uuid()->toString().'.'.($upload->guessExtension() ?? 'bin');
        $path = $directory.'/'.$name;

        $this->disk()->putFileAs($directory, $upload, $name);

        try {
            return $owner->files()->create([
                'category' => $category,
                'disk' => self::DISK,
                'path' => $path,
                'original_name' => self::cleanName($upload->getClientOriginalName()),
                'mime' => (string) $upload->getMimeType(),
                'size' => (int) $upload->getSize(),
                'uploaded_by' => $uploader?->id,
            ]);
        } catch (Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }
    }

    public function delete(File $file): void
    {
        $file->delete();
        $this->disk($file->disk)->delete($file->path);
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
