<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Notification;
use App\Models\User;
use App\Support\Incidents\IncidentCodes;
use App\Support\Incidents\IncidentStateMachine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Alta, edición y borrado de incidencias (hito 6B, §4.1 y §3.5). Cada acción va en una transacción; la edición y el
 * borrado vuelven a leer la incidencia con lockForUpdate.
 */
final class IncidentService
{
    public const CENTER_GONE = 'El centro seleccionado no existe.';

    public function __construct(
        private readonly IncidentMentions $mentions,
        private readonly IncidentAttachments $attachments,
        private readonly IncidentNotifier $notifier,
    ) {}

    /**
     * Ficheros al disco → transacción (centro con bloqueo compartido → fila → filas de adjuntos → menciones). El código
     * sale dentro de la transacción; si algo falla (una mención no válida), se deshace todo y se borran los ficheros.
     *
     * @param  array{center_id: int, incident_date: string, title: string, description: string}  $attributes
     * @param  list<UploadedFile>  $uploads
     */
    public function create(array $attributes, array $uploads, User $actor): Incident
    {
        $pending = $this->attachments->upload($uploads);

        try {
            return DB::transaction(function () use ($attributes, $pending, $actor): Incident {
                $this->assertCenter($attributes['center_id'], $actor);

                $incident = new Incident([
                    'incident_date' => $attributes['incident_date'],
                    'title' => $attributes['title'],
                    'description' => $attributes['description'],
                ]);
                $incident->forceFill([
                    'center_id' => $attributes['center_id'],
                    'code' => IncidentCodes::next(),
                    'status' => Incident::STATUS_OPEN,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ])->save();

                $this->attachments->attach($incident, $pending, $actor);
                $mentioned = $this->mentions->sync($incident, null, $attributes['description'], 'description');
                $this->notifier->notify($incident, IncidentNotifier::CREATED, $actor, $mentioned);

                return $incident->refresh();
            });
        } catch (Throwable $e) {
            $this->attachments->discardPending($pending);

            throw $e;
        }
    }

    /**
     * @param  array{incident_date: string, title: string, description: string}  $attributes
     */
    public function update(Incident $incident, array $attributes, User $actor): Incident
    {
        return DB::transaction(function () use ($incident, $attributes, $actor): Incident {
            $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            IncidentStateMachine::assertNotResolved($locked->status);

            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $mentioned = $this->mentions->sync($locked, null, $attributes['description'], 'description');

            if ($mentioned !== []) {
                $this->notifier->notify($locked, IncidentNotifier::MENTIONED, $actor, $mentioned);
            }

            return $locked->refresh();
        });
    }

    /**
     * Borrado definitivo: comentarios y menciones caen en cascada; las filas de files de la incidencia y de sus
     * comentarios y sus avisos de campana se borran aquí, y los ficheros, después del commit.
     */
    public function delete(Incident $incident): void
    {
        DB::transaction(function () use ($incident): void {
            $locked = Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
            $commentIds = IncidentComment::query()->where('incident_id', $locked->id)->pluck('id');

            $files = File::query()
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $own) => $own->where('fileable_type', $locked->getMorphClass())->where('fileable_id', $locked->id))
                    ->orWhere(fn (Builder $comments) => $comments
                        ->where('fileable_type', (new IncidentComment)->getMorphClass())
                        ->whereIn('fileable_id', $commentIds)))
                ->get();

            // Sin la incidencia, la campana llevaría a un 404.
            Notification::query()
                ->where('data->subject->type', 'incident')
                ->where('data->subject->id', $locked->id)
                ->delete();

            $locked->delete();
            File::query()->whereKey($files->modelKeys())->delete();
            IncidentAttachments::discardAfterCommit($files);
        });
    }

    /**
     * Dentro de la transacción, con bloqueo compartido de la fila del centro: un borrado del centro (CenterService::delete,
     * que actualiza esa fila) espera a que el alta confirme, sin serializar todas las altas del cliente con TenantLock.
     * Si el centro ya no existe o ya no es visible para quien crea, 422 en center_id (como StoreIncidentRequest).
     */
    private function assertCenter(int $centerId, User $actor): void
    {
        $center = Center::query()->visibleTo($actor)->whereKey($centerId)->sharedLock()->first();

        if ($center === null) {
            throw ValidationException::withMessages(['center_id' => [self::CENTER_GONE]]);
        }
    }
}
