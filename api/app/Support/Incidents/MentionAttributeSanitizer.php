<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Atributos de las marcas de mención: data-type solo si vale «mention» y data-id solo si es un entero positivo. Si no,
 * el atributo se quita (y el span deja de ser una mención).
 */
final class MentionAttributeSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedElements(): array
    {
        return ['span'];
    }

    public function getSupportedAttributes(): array
    {
        return ['data-type', 'data-id', 'data-label'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        return match ($attribute) {
            'data-type' => $value === 'mention' ? $value : null,
            'data-id' => preg_match('/^[1-9]\d{0,9}$/', $value) === 1 ? $value : null,
            default => mb_substr($value, 0, 160),
        };
    }
}
