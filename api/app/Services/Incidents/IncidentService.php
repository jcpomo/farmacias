<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\File;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\Notification;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Audit\AuditDiff;
use App\Support\Incidents\IncidentCodes;
use App\Support\Incidents\IncidentStateMachine;
use App\Support\Tenancy\TenantLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Alta, edición y borrado de incidencias (hito 6B, §4.1 y §3.5). Cada acción va en una transacción; el alta bloquea
 * antes el cliente (TenantLock) y la edición y el borrado vuelven a leer la incidencia con lockForUpdate (la edición
 * revalida además visibilidad y regla con IncidentLocks).
 */
final class IncidentService
{
    public const CENTER_GONE = 'El centro seleccionado no existe.';

    /** Campos de la incidencia que se auditan con su valor (hito 6C, §3.2). */
    public const AUDITED_FIELDS = ['title', 'incident_date'];

    /** La descripción (cifrada) se marca cambiada sin valor. */
    public const REDACTED_FIELDS = ['description'];

    public function __construct(
        private readonly IncidentMentions $mentions,
        private readonly IncidentAttachments $attachments,
        private readonly IncidentNotifier $notifier,
        private readonly TenantLock $lock,
    ) {}

    /**
     * Ficheros al disco → transacción (TenantLock → centro → código → fila → filas de adjuntos → menciones). El código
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
                $this->lock->acquire();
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
                Audit::record('incident.created', $incident, [], $actor);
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
            $locked = IncidentLocks::lock($incident, $actor, 'update');
            IncidentStateMachine::assertNotResolved($locked->status);

            $before = self::auditValues($locked);
            $locked->fill($attributes)->forceFill(['updated_by' => $actor->id])->save();
            $changes = AuditDiff::between($before, self::auditValues($locked), self::AUDITED_FIELDS, self::REDACTED_FIELDS);

            if ($changes !== []) {
                Audit::record('incident.updated', $locked, $changes, $actor);
            }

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
            // Primero el cliente y después la fila (como el alta y la edición): el registro de auditoría también
            // toca la fila del cliente y, en otro orden, dos peticiones podrían bloquearse entre sí.
            $this->lock->acquire();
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
            Audit::record('incident.deleted', $locked);
            IncidentAttachments::discardAfterCommit($files);
        });
    }

    /**
     * @return array{title: string, incident_date: string, description: string}
     */
    private static function auditValues(Incident $incident): array
    {
        return [
            'title' => $incident->title,
            'incident_date' => $incident->incident_date->toDateString(),
            'description' => $incident->description,
        ];
    }

    /**
     * Dentro de la transacción y con el cliente ya bloqueado (TenantLock): borrar, restaurar o editar un centro también
     * lo bloquean antes, así que el centro no cambia hasta el commit. Bloquear primero el cliente y después nada más
     * mantiene el orden de CenterService (cliente → centro) y serializa TenantSequence::next() en el primer código del
     * año. Si el centro ya no existe o ya no es visible para quien crea, 422 en center_id (como StoreIncidentRequest).
     */
    private function assertCenter(int $centerId, User $actor): void
    {
        $center = Center::query()->visibleTo($actor)->whereKey($centerId)->first();

        if ($center === null) {
            throw ValidationException::withMessages(['center_id' => [self::CENTER_GONE]]);
        }
    }
}
