<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

/**
 * Foto de un albarán (entrega o suelta): imagen por su contenido, hasta gesfar.shipments.photo_max_kb (10 MB).
 */
final class ShipmentPhotoRules
{
    /**
     * @return array<string, list<string>>
     */
    public static function rules(bool $required): array
    {
        return ['photo' => [
            $required ? 'required' : 'nullable',
            'file',
            'max:'.(int) config('gesfar.shipments.photo_max_kb'),
            'mimetypes:image/jpeg,image/png,image/webp',
        ]];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'photo.mimetypes' => 'La foto debe ser una imagen JPG, PNG o WEBP.',
            'photo.max' => 'La foto no puede superar los 10 MB.',
        ];
    }
}
