<?php

declare(strict_types=1);

namespace App\Http\Requests\Incidents;

use App\Rules\RichText;
use App\Services\Files\FileStorage;
use App\Services\Incidents\IncidentAttachments;
use App\Support\Incidents\IncidentHtml;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Reglas compartidas por los FormRequest de incidencias (hito 6B, §4.1 y §4.3).
 */
final class IncidentRules
{
    /** Tamaño máximo del HTML recibido, en caracteres (antes de sanear). */
    public const MAX_HTML = 20000;

    public const DESCRIPTION_REQUIRED = 'Escribe la descripción.';

    public const BODY_REQUIRED = 'Escribe el comentario.';

    public const NOTES_REQUIRED = 'Escribe las notas de resolución.';

    public const FUTURE_DATE = 'La fecha no puede ser posterior a hoy.';

    public const TOO_MANY = 'Puedes adjuntar como máximo 10 archivos.';

    public const BAD_TYPE = 'Tipo de archivo no permitido. Sube un PDF, una imagen (JPG, PNG o WEBP) o un documento de Word, Excel u OpenDocument.';

    /**
     * @return list<mixed>
     */
    public static function html(string $requiredMessage): array
    {
        return ['bail', 'required', 'string', 'max:'.self::MAX_HTML, new RichText($requiredMessage)];
    }

    /**
     * Fecha (no futura en display_timezone), título y descripción: alta y edición.
     *
     * @return array<string, list<mixed>>
     */
    public static function incidentFields(): array
    {
        return [
            'incident_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'title' => ['required', 'string', 'max:160'],
            'description' => self::html(self::DESCRIPTION_REQUIRED),
        ];
    }

    /**
     * @return array{incident_date: string, title: string, description: string}
     */
    public static function fieldValues(FormRequest $request): array
    {
        return [
            'incident_date' => (string) $request->validated('incident_date'),
            'title' => (string) $request->validated('title'),
            'description' => IncidentHtml::sanitize((string) $request->validated('description')),
        ];
    }

    /**
     * attachments[] (hasta IncidentAttachments::MAX), con el tipo por el contenido y el tamaño de config/gesfar/files.php.
     *
     * @return array<string, list<mixed>>
     */
    public static function attachments(bool $required): array
    {
        /** @var list<string> $mimes */
        $mimes = config('gesfar.files.mimes');

        return [
            'attachments' => [$required ? 'required' : 'sometimes', 'array', 'max:'.IncidentAttachments::MAX],
            'attachments.*' => ['bail', 'file', 'max:'.(int) config('gesfar.files.max_kb'), function (string $attribute, mixed $value, Closure $fail) use ($mimes): void {
                if (! $value instanceof UploadedFile || ! in_array(FileStorage::detectMime($value), $mimes, true)) {
                    $fail(self::BAD_TYPE);
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'incident_date.before_or_equal' => self::FUTURE_DATE,
            'description.required' => self::DESCRIPTION_REQUIRED,
            'body.required' => self::BODY_REQUIRED,
            'resolution_notes.required' => self::NOTES_REQUIRED,
            'attachments.required' => 'Elige al menos un archivo.',
            'attachments.array' => 'Los adjuntos deben enviarse como una lista de archivos (attachments[]).',
            'attachments.max' => self::TOO_MANY,
            'attachments.*.file' => 'El adjunto no es un archivo válido.',
            'attachments.*.max' => 'El archivo supera el tamaño máximo permitido (:max KB).',
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    public static function uploads(FormRequest $request): array
    {
        /** @var mixed $files */
        $files = $request->file('attachments');

        return is_array($files)
            ? array_values(array_filter($files, fn (mixed $file): bool => $file instanceof UploadedFile))
            : [];
    }

    public static function today(): string
    {
        return now()->timezone((string) config('gesfar.app.display_timezone'))->toDateString();
    }
}
