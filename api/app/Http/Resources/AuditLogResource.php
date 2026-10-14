<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Registro de auditoría (hito 6C, §3.4). `actor` es siempre un objeto: sin usuario, id null y el nombre guardado
 * («Invitación pública», «Desconocido»).
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'event_label' => AuditLog::eventLabel($this->event),
            'actor' => ['id' => $this->actor_id, 'name' => $this->actor_name],
            'subject' => ['type' => $this->subject_type, 'id' => $this->subject_id, 'label' => $this->subject_label],
            'changes' => self::presentChanges($this->subject_type, $this->changes ?? []),
            'ip' => $this->ip,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * De {campo: {...}} a una lista con la etiqueta del campo (config/gesfar/audit.php, fields): {field, label, old, new},
     * {field, label, redacted: true} o {field, label, added, removed}.
     *
     * @param  array<array-key, mixed>  $changes
     * @return list<array<string, mixed>>
     */
    public static function presentChanges(string $subjectType, array $changes): array
    {
        $labels = (array) config('gesfar.audit.fields.'.$subjectType, []);
        $rows = [];

        foreach ($changes as $field => $change) {
            $field = (string) $field;
            $change = is_array($change) ? $change : [];
            $label = $labels[$field] ?? null;
            $row = ['field' => $field, 'label' => is_string($label) ? $label : $field];

            $rows[] = match (true) {
                ($change['redacted'] ?? false) === true => [...$row, 'redacted' => true],
                array_key_exists('added', $change) => [...$row, 'added' => $change['added'], 'removed' => $change['removed'] ?? []],
                default => [...$row, 'old' => $change['old'] ?? null, 'new' => $change['new'] ?? null],
            };
        }

        return $rows;
    }
}
