<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use App\Models\ErrorReport;
use App\Support\Monitoring\ErrorSanitizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Error de la web (hito 8, §3.3). Longitudes estrictas: la web recorta antes de enviar. Solo se usan estos campos
 * (`validated()`); el resto del cuerpo se descarta sin guardarse.
 */
class StoreClientErrorRequest extends FormRequest
{
    /** La ruta se recorta después a ErrorSanitizer::PATH_LIMIT; aquí solo se frena lo desproporcionado. */
    public const PATH_MAX = 2000;

    public const RELEASE_MAX = 64;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source' => ['required', 'string', Rule::in([ErrorReport::SOURCE_WEB_BROWSER, ErrorReport::SOURCE_WEB_SERVER])],
            'message' => ['required', 'string', 'max:'.ErrorSanitizer::MESSAGE_LIMIT],
            'stack' => ['nullable', 'string', 'max:'.ErrorSanitizer::TRACE_LIMIT],
            'path' => ['required', 'string', 'starts_with:/', 'max:'.self::PATH_MAX],
            'release' => ['nullable', 'string', 'max:'.self::RELEASE_MAX],
        ];
    }
}
