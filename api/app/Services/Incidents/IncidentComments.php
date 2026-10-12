<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Support\Incidents\IncidentAbilities;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Comentarios de una incidencia (hito 6B, §4.1). Cada acción bloquea la incidencia (lockForUpdate) y exige que no esté
 * resuelta. Editar y borrar revalidan con las filas bloqueadas lo que la Policy comprobó antes (visibilidad, autoría y
 * ventana de 15 minutos): pudo cambiar mientras se esperaba el bloqueo.
 */
final class IncidentComments
{
    public function __construct(
        private readonly IncidentMentions $mentions,
        private readonly IncidentAttachments $attachments,
        private readonly IncidentNotifier $notifier,
    ) {}

    /**
     * Ficheros al disco → transacción (entrada → filas de adjuntos → menciones). Si algo falla, se deshace todo y se
     * borran los ficheros subidos.
     *
     * @param  list<UploadedFile>  $uploads
     */
    public function add(Incident $incident, string $body, array $uploads, User $actor): Incident
    {
        $pending = $this->attachments->upload($uploads);

        try {
            return DB::transaction(function () use ($incident, $body, $pending, $actor): Incident {
                $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
                IncidentStateMachine::assertNotResolved($locked->status);

                $comment = $locked->timeline()->create([
                    'user_id' => $actor->id,
                    'type' => IncidentComment::TYPE_COMMENT,
                    'body' => $body,
                ]);

                $this->attachments->attach($comment, $pending, $actor);
                $mentioned = $this->mentions->sync($locked, $comment, $body, 'body');
                $this->notifier->notify($locked, IncidentNotifier::COMMENTED, $actor, $mentioned);

                return $locked;
            });
        } catch (Throwable $e) {
            $this->attachments->discardPending($pending);

            throw $e;
        }
    }

    public function edit(Incident $incident, IncidentComment $comment, string $body, User $actor): Incident
    {
        return DB::transaction(function () use ($incident, $comment, $body, $actor): Incident {
            [$locked, $row] = $this->lockComment($incident, $comment, $actor);

            $row->forceFill(['body' => $body, 'edited_at' => now()])->save();
            $mentioned = $this->mentions->sync($locked, $row, $body, 'body');

            if ($mentioned !== []) {
                $this->notifier->notify($locked, IncidentNotifier::MENTIONED, $actor, $mentioned);
            }

            return $locked;
        });
    }

    /**
     * Las menciones del comentario caen en cascada; sus adjuntos se borran aquí y sus ficheros, después del commit.
     */
    public function delete(Incident $incident, IncidentComment $comment, User $actor): void
    {
        DB::transaction(function () use ($incident, $comment, $actor): void {
            [, $row] = $this->lockComment($incident, $comment, $actor);
            $files = $row->files()->get();

            $row->delete();
            File::query()->whereKey($files->modelKeys())->delete();
            IncidentAttachments::discardAfterCommit($files);
        });
    }

    /**
     * Incidencia y comentario bloqueados y revalidados: visible para $actor (si no, 404), $actor puede todavía editar o
     * borrar el comentario (si no, 403 con el motivo de IncidentAbilities) y la incidencia sin resolver (si no, 422).
     *
     * @return array{0: Incident, 1: IncidentComment}
     */
    private function lockComment(Incident $incident, IncidentComment $comment, User $actor): array
    {
        $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isVisibleTo($actor)) {
            throw (new ModelNotFoundException)->setModel(Incident::class, [$incident->id]);
        }

        $row = $locked->comments()->whereKey($comment->id)->lockForUpdate()->firstOrFail();
        $denial = IncidentAbilities::commentDenial($actor, $row);

        if ($denial !== null) {
            throw ApiException::forbidden($denial);
        }

        IncidentStateMachine::assertNotResolved($locked->status);

        return [$locked, $row];
    }
}
