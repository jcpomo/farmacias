<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreShipmentPhotoRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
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
        return ShipmentPhotoRules::rules(required: true);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ShipmentPhotoRules::messages();
    }

    public function photo(): UploadedFile
    {
        $photo = $this->file('photo');
        assert($photo instanceof UploadedFile);

        return $photo;
    }
}
