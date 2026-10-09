<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers\Steps;

use App\Models\Center;

/**
 * Paso 2 — Tipología. Regla condicional 1.
 */
final class CenterStep2Rules extends CenterStepRules
{
    public function step(): int
    {
        return 2;
    }

    public function rules(array $data, ?Center $editing = null): array
    {
        return [
            ...self::multiple('tipologia'),
            'tipologia_especificar' => self::contains($data, 'tipologia', 'otros') ? self::text(255, true) : self::HIDDEN,
        ];
    }
}
