<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Firma de entrega: `data:image/png;base64,...` que decodifica (base64 estricto), empieza por la firma PNG y pesa
 * como mucho gesfar.shipments.signature_max_bytes (1 MB). Se comprueba la longitud antes de decodificar.
 */
final class PngDataUri implements ValidationRule
{
    public const PREFIX = 'data:image/png;base64,';

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::maxEncodedLength()) {
            $fail('La firma no puede superar 1 MB.');

            return;
        }

        $png = is_string($value) ? self::decode($value) : null;

        if ($png === null) {
            $fail('La firma debe ser una imagen PNG.');

            return;
        }

        if (strlen($png) > self::maxBytes()) {
            $fail('La firma no puede superar 1 MB.');
        }
    }

    /**
     * Bytes de la imagen, o null si no es un data URI PNG válido.
     */
    public static function decode(string $value): ?string
    {
        if (! str_starts_with($value, self::PREFIX)) {
            return null;
        }

        $bytes = base64_decode(substr($value, strlen(self::PREFIX)), true);

        return is_string($bytes) && str_starts_with($bytes, self::PNG_MAGIC) ? $bytes : null;
    }

    private static function maxBytes(): int
    {
        return (int) config('gesfar.shipments.signature_max_bytes');
    }

    private static function maxEncodedLength(): int
    {
        return strlen(self::PREFIX) + 4 * (int) ceil(self::maxBytes() / 3);
    }
}
