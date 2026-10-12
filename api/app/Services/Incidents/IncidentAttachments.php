<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\PendingUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Adjuntos de incidencias y comentarios (hito 6B, §3.1 y §3.5): files de categoría attachment, hasta MAX por dueño.
 * Los ficheros se suben ANTES de la transacción (upload), sus filas se crean dentro (attach) y, si la transacción falla,
 * quien llama los borra (discardPending). Los ficheros de lo que se borra salen del disco después del commit.
 */
final class IncidentAttachments
{
    public const MAX = 10;

    public const FULL = 'Esta incidencia ya tiene el máximo de 10 adjuntos.';

    /** Carpeta de tenants/{id}/ donde se suben los adjuntos de incidencias y de sus comentarios. */
    public const AREA = 'incidents';

    public function __construct(private readonly FileStorage $files) {}

    /**
     * Sube los ficheros al disco, fuera de cualquier transacción. Si falla uno, borra los ya subidos.
     *
     * @param  list<UploadedFile>  $uploads
     * @return list<PendingUpload>
     */
    public function upload(array $uploads): array
    {
        $pending = [];

        try {
            foreach ($uploads as $upload) {
                $pending[] = $this->files->put(self::AREA, $upload);
            }
        } catch (Throwable $e) {
            $this->files->discard($pending);

            throw $e;
        }

        return $pending;
    }

    /**
     * Dentro de la transacción: crea las filas de files de los ficheros ya subidos.
     *
     * @param  list<PendingUpload>  $pending
     */
    public function attach(Incident|IncidentComment $owner, array $pending, User $actor): void
    {
        foreach ($pending as $upload) {
            $this->files->attach($owner, $upload, File::CATEGORY_ATTACHMENT, $actor);
        }
    }

    /**
     * Si la transacción falla: borra del disco los ficheros subidos con upload().
     *
     * @param  list<PendingUpload>  $pending
     */
    public function discardPending(array $pending): void
    {
        $this->files->discard($pending);
    }

    /**
     * Con la incidencia bloqueada: los que tiene más los que llegan no superan MAX (si no, 422 en attachments).
     */
    public function assertRoom(Incident $incident, int $adding): void
    {
        if ($incident->attachments()->count() + $adding > self::MAX) {
            throw ValidationException::withMessages(['attachments' => [self::FULL]]);
        }
    }

    /**
     * @param  iterable<File>  $files
     */
    public static function discard(iterable $files): void
    {
        foreach ($files as $file) {
            Storage::disk($file->disk)->delete($file->path);
        }
    }

    /**
     * Quita los ficheros del disco cuando se confirme la transacción en curso; si se deshace, se quedan (sus filas
     * vuelven con ella). Fuera de una transacción, en el momento.
     *
     * @param  Collection<int, File>  $files
     */
    public static function discardAfterCommit(Collection $files): void
    {
        DB::afterCommit(fn () => self::discard($files));
    }
}
