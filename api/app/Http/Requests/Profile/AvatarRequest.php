<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class AvatarRequest extends FormRequest
{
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
        $mimes = config('gesfar.files.avatar_mimes');

        return [
            'avatar' => ['required', 'file', 'max:'.(int) config('gesfar.files.avatar_max_kb'), 'mimetypes:'.implode(',', $mimes)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'avatar.mimetypes' => 'El avatar debe ser una imagen JPG, PNG o WEBP.',
            'avatar.max' => 'La imagen no puede superar los 2 MB.',
        ];
    }

    public function upload(): UploadedFile
    {
        $file = $this->file('avatar');
        assert($file instanceof UploadedFile);

        return $file;
    }
}
