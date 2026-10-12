<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\User;
use App\Notifications\Incidents\IncidentCommentedNotification;
use App\Notifications\Incidents\IncidentCreatedNotification;
use App\Notifications\Incidents\IncidentMentionedNotification;
use App\Notifications\Incidents\IncidentNotification;
use App\Notifications\Incidents\IncidentReopenedNotification;
use App\Notifications\Incidents\IncidentResolvedNotification;
use App\Notifications\Incidents\IncidentSnapshot;
use App\Notifications\Incidents\IncidentStartedNotification;
use App\Support\Notifications\BellData;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use InvalidArgumentException;

/**
 * Único punto que decide los destinatarios de los avisos de incidencias (hito 6B, §5). Nunca avisa al autor de la
 * acción, a inactivos o borrados, ni a quien no ve la incidencia en ese momento. Un aviso por persona y acción: quien
 * está entre los mencionados nuevos de la acción recibe solo incident.mentioned. Se llama dentro de la transacción de
 * cada acción: los avisos van con afterCommit y no salen si se deshace.
 */
final class IncidentNotifier
{
    public const CREATED = 'incident.created';

    public const MENTIONED = 'incident.mentioned';

    public const COMMENTED = 'incident.commented';

    public const STARTED = 'incident.started';

    public const RESOLVED = 'incident.resolved';

    public const REOPENED = 'incident.reopened';

    public const KINDS = [self::CREATED, self::MENTIONED, self::COMMENTED, self::STARTED, self::RESOLVED, self::REOPENED];

    public function __construct(
        private readonly TenantContext $context,
        private readonly IncidentAudience $audience,
    ) {}

    /**
     * @param  list<int>  $mentioned  ids de las menciones NUEVAS de esta acción (IncidentMentions::sync)
     */
    public function notify(Incident $incident, string $kind, User $actor, array $mentioned = []): void
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Tipo de aviso de incidencia desconocido: {$kind}.");
        }

        $tenantId = $this->context->id();
        $snapshot = IncidentSnapshot::of($incident);
        $by = BellData::actor($actor);

        $mentionedUsers = $this->eligible($incident, $mentioned, $actor);

        if ($mentionedUsers->isNotEmpty()) {
            NotificationFacade::send($mentionedUsers->values(), new IncidentMentionedNotification($tenantId, $snapshot, $by));
        }

        if ($kind === self::MENTIONED) {
            return;
        }

        $others = $this->eligible($incident, $this->recipientIds($incident, $kind), $actor)
            ->except($mentionedUsers->modelKeys());

        if ($others->isNotEmpty()) {
            NotificationFacade::send($others->values(), $this->build($kind, $tenantId, $snapshot, $by));
        }
    }

    /**
     * @return list<int>
     */
    private function recipientIds(Incident $incident, string $kind): array
    {
        $ids = match ($kind) {
            self::CREATED => $this->audience->resolvers($incident)->modelKeys(),
            self::COMMENTED, self::RESOLVED => $this->participants($incident),
            self::STARTED => [$incident->created_by],
            self::REOPENED => [...$this->participants($incident), ...$this->audience->resolvers($incident)->modelKeys()],
            default => [],
        };

        return array_values(array_map(intval(...), $ids));
    }

    /**
     * Quien la creó, quien ha escrito algún comentario y quien ha sido mencionado en ella.
     *
     * @return list<int>
     */
    private function participants(Incident $incident): array
    {
        $commenters = IncidentComment::query()->where('incident_id', $incident->id)
            ->where('type', IncidentComment::TYPE_COMMENT)->pluck('user_id');
        $mentioned = IncidentMention::query()->where('incident_id', $incident->id)->pluck('user_id');

        return $commenters->merge($mentioned)->push($incident->created_by)
            ->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
    }

    /**
     * Usuarios del cliente que pueden recibir el aviso, indexados por id: sin el autor, activos, no borrados y que ven
     * la incidencia (incidents.view + Incident::isVisibleTo).
     *
     * @param  list<int>  $ids
     * @return Collection<int, User>
     */
    private function eligible(Incident $incident, array $ids, User $actor): Collection
    {
        $ids = array_values(array_diff(array_unique($ids), [$actor->id]));

        if ($ids === []) {
            return new Collection;
        }

        return User::query()->inCurrentTenant()->whereKey($ids)->get()
            ->filter(fn (User $user): bool => $this->audience->canSee($user, $incident))
            ->keyBy('id');
    }

    /**
     * @param  array{id: int, name: string}  $by
     */
    private function build(string $kind, int $tenantId, IncidentSnapshot $snapshot, array $by): IncidentNotification
    {
        return match ($kind) {
            self::CREATED => new IncidentCreatedNotification($tenantId, $snapshot, $by),
            self::COMMENTED => new IncidentCommentedNotification($tenantId, $snapshot, $by),
            self::STARTED => new IncidentStartedNotification($tenantId, $snapshot, $by),
            self::RESOLVED => new IncidentResolvedNotification($tenantId, $snapshot, $by),
            self::REOPENED => new IncidentReopenedNotification($tenantId, $snapshot, $by),
            default => throw new InvalidArgumentException("Tipo de aviso de incidencia sin clase: {$kind}."),
        };
    }
}
