<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Models\Shipment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReturnShipmentRequest extends FormRequest
{
    public const ITEM_NOT_IN_SHIPMENT = 'Esta línea no pertenece al albarán.';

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
        $shipment = $this->route('shipment');
        assert($shipment instanceof Shipment);

        return [
            'reason' => ['required', 'string', 'max:500'],
            'returned_item_ids' => ['sometimes', 'array'],
            'returned_item_ids.*' => ['integer', 'distinct', Rule::in($shipment->items()->pluck('id')->all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['returned_item_ids.*.in' => self::ITEM_NOT_IN_SHIPMENT];
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * @return list<int>
     */
    public function itemIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('returned_item_ids', [])));
    }
}
