<?php

declare(strict_types=1);

namespace App\Services\Incidents;

use App\Models\Center;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\IncidentMention;
use App\Models\User;
use App\Support\Incidents\IncidentHtml;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Menciones de la descripción o de un comentario (hito 6B, §4.2). La única fuente son las marcas del HTML ya saneado;
 * incident_mentions se sincroniza con ellas. Se llama dentro de la transacción de quien guarda el texto.
 */
final class IncidentMentions
{
    public const NOT_MENTIONABLE = 'No puedes mencionar a este usuario';

    public function __construct(private readonly IncidentAudience $audience) {}

    /**
     * Sincroniza las menciones del texto ($comment null = descripción) y devuelve los ids nuevos (los que no estaban
     * antes en ese texto), que son los que avisan. Solo se validan los nuevos: una mención que ya estaba se conserva
     * aunque esa persona ya no se pueda mencionar. Un id nuevo no válido → 422 en $field y no se guarda nada.
     *
     * @return list<int>
     */
    public function sync(Incident $incident, ?IncidentComment $comment, string $html, string $field): array
    {
        if ($comment !== null && $comment->incident_id !== $incident->id) {
            throw new \LogicException('El comentario no pertenece a la incidencia.');
        }

        $ids = IncidentHtml::mentionIds($html);
        $current = $this->query($incident, $comment)->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
        $new = array_values(array_diff($ids, $current));

        if ($new !== []) {
            $center = Center::withTrashed()->findOrFail($incident->center_id);
            $valid = User::query()->inCurrentTenant()->whereKey($new)->get()
                ->filter(fn (User $user): bool => $this->audience->canBeMentioned($user, $center));

            if ($valid->count() !== count($new)) {
                throw ValidationException::withMessages([$field => [self::NOT_MENTIONABLE]]);
            }
        }

        $this->query($incident, $comment)->whereNotIn('user_id', $ids)->delete();

        foreach ($new as $userId) {
            IncidentMention::query()->create([
                'incident_id' => $incident->id,
                'incident_comment_id' => $comment?->id,
                'user_id' => $userId,
            ]);
        }

        return $new;
    }

    /**
     * @return Builder<IncidentMention>
     */
    private function query(Incident $incident, ?IncidentComment $comment): Builder
    {
        $query = IncidentMention::query()->where('incident_id', $incident->id);

        return $comment === null
            ? $query->whereNull('incident_comment_id')
            : $query->where('incident_comment_id', $comment->id);
    }
}
