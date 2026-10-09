<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta (POST /shipments) y edición (PUT /shipments/{id}) con el cuerpo completo: no hay edición parcial (hito 5, §3.3).
 * Si el conductor es asignable lo decide ShipmentService con el cliente bloqueado, no este validador.
 */
class SaveShipmentRequest extends FormRequest
{
    public const CENTER_NOT_SERVED = 'La farmacia elegida no atiende este centro.';

    private const BOOLEANS = ['has_food_box', 'has_diapers', 'documentation_included', 'has_room_cooler', 'has_cold_chain_cooler'];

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
        $actor = $this->user();
        assert($actor instanceof User);
        $shipment = $this->shipment();

        return [
            'type' => ['required', 'string', Rule::in(Shipment::FORM_TYPES)],
            'pharmacy_id' => ['bail', 'required', 'integer', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $actor)],
            'center_id' => ['bail', 'required', 'integer', new TenantExists(Center::class), new VisibleTo(Center::class, $actor)],
            'driver_id' => ['bail', 'nullable', 'integer', new TenantExists(User::class)],
            'scheduled_at' => ['nullable', 'date'],
            'num_packages' => ['sometimes', 'integer', 'between:0,999'],
            'num_containers' => ['sometimes', 'integer', 'between:0,999'],
            'container_serials' => ['nullable', 'string', 'max:255'],
            'has_food_box' => ['sometimes', 'boolean'],
            'has_diapers' => ['sometimes', 'boolean'],
            'other_products' => ['nullable', 'string', 'max:500'],
            'documentation_included' => ['sometimes', 'boolean'],
            'has_room_cooler' => ['sometimes', 'boolean'],
            'room_cooler_serial' => ['nullable', 'string', 'max:100'],
            'has_cold_chain_cooler' => ['sometimes', 'boolean'],
            'cold_chain_cooler_serial' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['present', 'array', 'max:200'],
            'items.*' => ['array'],
            // Al crear no hay líneas que actualizar; al editar, el id debe ser de una línea de ESTE albarán.
            'items.*.id' => $shipment === null
                ? ['prohibited']
                : ['nullable', 'integer', 'distinct', Rule::in($shipment->items()->pluck('id')->all())],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.national_code' => ['nullable', 'string', 'max:20'],
            'items.*.quantity' => ['required', 'integer', 'between:1,99999'],
            'items.*.batch' => ['nullable', 'string', 'max:100'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.requires_cold_chain' => ['sometimes', 'boolean'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'publish' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.*.id.in' => ReturnShipmentRequest::ITEM_NOT_IN_SHIPMENT,
            'items.*.id.prohibited' => 'Una línea nueva no lleva id.',
        ];
    }

    /**
     * El centro debe estar atendido por la farmacia del albarán (center_pharmacy). Solo si los dos ids son válidos.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['pharmacy_id', 'center_id'])) {
                return;
            }

            $served = DB::table('center_pharmacy')
                ->where('center_id', (int) $this->input('center_id'))
                ->where('pharmacy_id', (int) $this->input('pharmacy_id'))
                ->exists();

            if (! $served) {
                $validator->errors()->add('center_id', self::CENTER_NOT_SERVED);
            }
        }];
    }

    /**
     * Columnas del albarán ya normalizadas.
     *
     * @return array<string, mixed>
     */
    public function shipmentAttributes(): array
    {
        $data = $this->validated();
        $booleans = [];

        foreach (self::BOOLEANS as $field) {
            $booleans[$field] = (bool) ($data[$field] ?? false);
        }

        return [
            'type' => (string) $data['type'],
            'pharmacy_id' => (int) $data['pharmacy_id'],
            'center_id' => (int) $data['center_id'],
            'driver_id' => isset($data['driver_id']) ? (int) $data['driver_id'] : null,
            // Eloquent guardaría la hora local de una fecha con desfase: se pasa a UTC antes.
            'scheduled_at' => isset($data['scheduled_at']) ? Carbon::parse((string) $data['scheduled_at'])->utc() : null,
            'num_packages' => (int) ($data['num_packages'] ?? 0),
            'num_containers' => (int) ($data['num_containers'] ?? 0),
            'container_serials' => $data['container_serials'] ?? null,
            'other_products' => $data['other_products'] ?? null,
            ...$booleans,
            // El número de serie de una nevera que no se lleva no se guarda.
            'room_cooler_serial' => $booleans['has_room_cooler'] ? ($data['room_cooler_serial'] ?? null) : null,
            'cold_chain_cooler_serial' => $booleans['has_cold_chain_cooler'] ? ($data['cold_chain_cooler_serial'] ?? null) : null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * Líneas en el orden recibido (la posición es el índice).
     *
     * @return list<array{id: int|null, name: string, national_code: string|null, quantity: int, batch: string|null, expiry_date: string|null, requires_cold_chain: bool, notes: string|null}>
     */
    public function itemRows(): array
    {
        $rows = [];

        // validated() inserta las claves en el orden de las reglas (las líneas con id primero): se recupera el orden recibido.
        $validated = (array) $this->validated('items');
        ksort($validated);

        foreach ($validated as $item) {
            assert(is_array($item));
            $rows[] = [
                'id' => isset($item['id']) ? (int) $item['id'] : null,
                'name' => (string) $item['name'],
                'national_code' => $item['national_code'] ?? null,
                'quantity' => (int) $item['quantity'],
                'batch' => $item['batch'] ?? null,
                'expiry_date' => $item['expiry_date'] ?? null,
                'requires_cold_chain' => (bool) ($item['requires_cold_chain'] ?? false),
                'notes' => $item['notes'] ?? null,
            ];
        }

        return $rows;
    }

    public function wantsPublish(): bool
    {
        return $this->boolean('publish');
    }

    private function shipment(): ?Shipment
    {
        $shipment = $this->route('shipment');

        return $shipment instanceof Shipment ? $shipment : null;
    }
}
