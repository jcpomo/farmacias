<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Services\Files\PendingUpload;
use App\Support\Incidents\IncidentAbilities;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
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
     * El archivo es un adjunto de incidencia o de comentario. Decide por fileable_type, sin cargar el dueño.
     */
    public static function owns(File $file): bool
    {
        return in_array($file->fileable_type, [(new Incident)->getMorphClass(), (new IncidentComment)->getMorphClass()], true);
    }

    /**
     * POST /incidents/{id}/attachments: ficheros al disco → transacción (incidencia bloqueada, visible, con la regla de
     * editarla y sin resolver, sin pasar de MAX → filas). Si algo falla, se borran los ficheros subidos.
     *
     * @param  list<UploadedFile>  $uploads
     */
    public function add(Incident $incident, array $uploads, User $actor): Incident
    {
        $pending = $this->upload($uploads);

        try {
            return DB::transaction(function () use ($incident, $pending, $actor): Incident {
                $locked = IncidentLocks::lock($incident, $actor, 'update');
                IncidentStateMachine::assertNotResolved($locked->status);
                $this->assertRoom($locked, count($pending));

                $this->attach($locked, $pending, $actor);
                $locked->forceFill(['updated_by' => $actor->id])->save();

                return $locked;
            });
        } catch (Throwable $e) {
            $this->discardPending($pending);

            throw $e;
        }
    }

    /**
     * DELETE /files/{id} de un adjunto de incidencia o de comentario. FilePolicy autorizó antes; aquí, con la incidencia
     * bloqueada, se revalida: visible para $actor (404), regla de editar la incidencia o el comentario del que cuelga
     * (403 con el motivo) y sin resolver (422). El fichero sale del disco después del commit.
     */
    public function delete(File $file, User $actor): void
    {
        DB::transaction(function () use ($file, $actor): void {
            $comment = $file->fileable_type === (new IncidentComment)->getMorphClass()
                ? IncidentComment::query()->findOrFail($file->fileable_id)
                : null;

            if ($comment === null && $file->fileable_type !== (new Incident)->getMorphClass()) {
                throw new LogicException('El archivo no es un adjunto de incidencia.');
            }

            $locked = Incident::query()->whereKey($comment instanceof IncidentComment ? $comment->incident_id : $file->fileable_id)->lockForUpdate()->firstOrFail();

            if (! $locked->isVisibleTo($actor)) {
                throw (new ModelNotFoundException)->setModel(Incident::class, [$locked->id]);
            }

            if ($comment === null && ! IncidentAbilities::mayEdit($actor, $locked)) {
                throw ApiException::forbidden();
            }

            $denial = $comment === null ? null : IncidentAbilities::commentDenial($actor, $comment);

            if ($denial !== null) {
                throw ApiException::forbidden($denial);
            }

            IncidentStateMachine::assertNotResolved($locked->status);

            File::query()->whereKey($file->id)->delete();
            self::discardAfterCommit(collect([$file]));
        });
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
