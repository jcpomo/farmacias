<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Rules\PngDataUri;
use App\Services\Shipments\Delivery;
use Illuminate\Http\UploadedFile;

/**
 * Entrega (multipart/form-data): lo de la salida más quién recibe, la firma PNG en base64 y una foto opcional.
 */
class DeliverShipmentRequest extends DepartShipmentRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'signer_name' => ['required', 'string', 'max:255'],
            'signer_id_document' => ['nullable', 'string', 'max:50'],
            'signature' => ['required', 'string', new PngDataUri],
            ...ShipmentPhotoRules::rules(required: false),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ShipmentPhotoRules::messages();
    }

    public function delivery(): Delivery
    {
        $png = PngDataUri::decode((string) $this->validated('signature'));
        assert($png !== null);
        $document = $this->validated('signer_id_document');
        $photo = $this->file('photo');

        return new Delivery(
            occurredAt: $this->occurredAt(),
            signerName: (string) $this->validated('signer_name'),
            signerIdDocument: is_string($document) ? $document : null,
            signaturePng: $png,
            roomTemp: $this->roomTemp(),
            coldChainTemp: $this->coldChainTemp(),
            photo: $photo instanceof UploadedFile ? $photo : null,
        );
    }
}
