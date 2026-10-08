<?php

declare(strict_types=1);

namespace App\Http\Requests\Files;

use App\Services\Files\FileStorage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreFileRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:` sobre la ficha dueña.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var list<string> $mimes */
        $mimes = config('gesfar.files.mimes');

        return [
            'file' => ['required', 'file', 'max:'.(int) config('gesfar.files.max_kb'), function (string $attribute, mixed $value, Closure $fail) use ($mimes): void {
                if (! $value instanceof UploadedFile || ! in_array(FileStorage::detectMime($value), $mimes, true)) {
                    $fail('Tipo de archivo no permitido. Sube un PDF, una imagen (JPG, PNG o WEBP) o un documento de Word, Excel u OpenDocument.');
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.max' => 'El archivo supera el tamaño máximo permitido (:max KB).',
        ];
    }

    public function upload(): UploadedFile
    {
        $file = $this->file('file');
        assert($file instanceof UploadedFile);

        return $file;
    }
}
