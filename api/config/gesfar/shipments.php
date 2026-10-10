<?php

declare(strict_types=1);

return [
    // Rangos válidos en °C (extremos incluidos). is_out_of_range se calcula al guardar cada lectura y no cambia si luego
    // cambian estos valores (hito 5, §2).
    'temperature_ranges' => [
        'room' => ['min' => 15, 'max' => 25],
        'cold_chain' => ['min' => 2, 'max' => 8],
    ],
    'max_photos' => 20,
    'photo_max_kb' => 10240,
    'signature_max_bytes' => 1048576,
    // occurred_at y recorded_at admiten este margen hacia el futuro (relojes desajustados).
    'clock_tolerance_minutes' => 5,
];
