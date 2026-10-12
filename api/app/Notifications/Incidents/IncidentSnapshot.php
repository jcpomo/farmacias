<?php

declare(strict_types=1);

namespace App\Notifications\Incidents;

use App\Models\Incident;

/**
 * Datos ya resueltos de una incidencia para sus avisos (no el modelo): solo código y centro, nunca título, descripción,
 * comentarios ni notas (hito 6B, §5).
 */
final readonly class IncidentSnapshot
{
    public function __construct(
        public int $id,
        public string $code,
        public string $centerName,
    ) {}

    public static function of(Incident $incident): self
    {
        $incident->loadMissing('center');

        return new self($incident->id, $incident->code, (string) $incident->center?->nombre_centro);
    }

    /**
     * «INC-2026-0003 · Residencia Los Olivos».
     */
    public function label(): string
    {
        return $this->centerName === '' ? $this->code : "{$this->code} · {$this->centerName}";
    }
}
