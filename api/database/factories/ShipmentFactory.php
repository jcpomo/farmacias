<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Shipment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Albarán de ejemplo. pharmacy_id y center_id los pone quien lo crea (makeShipment() en las pruebas). El código no
 * consume la secuencia del cliente.
 *
 * @extends Factory<Shipment>
 */
class ShipmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'code' => 'ALB-TEST-'.fake()->unique()->numerify('######'),
            'type' => Shipment::TYPE_RESIDENCIA,
            'status' => Shipment::STATUS_DRAFT,
            'scheduled_at' => now()->addDay()->startOfHour(),
            'num_packages' => 2,
            'num_containers' => 1,
        ];
    }
}
