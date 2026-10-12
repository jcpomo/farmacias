<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Incident;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Incidencia de ejemplo. center_id y los autores los pone quien la crea (makeIncident() en las pruebas). El código no
 * consume la secuencia del cliente.
 *
 * @extends Factory<Incident>
 */
class IncidentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => 'INC-TEST-'.fake()->unique()->numerify('######'),
            'incident_date' => now()->toDateString(),
            'title' => 'Nevera de la planta 2 sin frío',
            'description' => '<p>La nevera no enfría.</p>',
            'status' => Incident::STATUS_OPEN,
        ];
    }
}
