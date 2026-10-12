<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Incidents\IncidentHtml;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * HTML de incidencias: un texto que queda vacío tras sanear (IncidentHtml) cuenta como vacío para «requerido».
 */
final class RichText implements ValidationRule
{
    public function __construct(private readonly string $requiredMessage) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || IncidentHtml::isBlank(IncidentHtml::sanitize($value))) {
            $fail($this->requiredMessage);
        }
    }
}
