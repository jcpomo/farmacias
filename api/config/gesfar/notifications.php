<?php

declare(strict_types=1);

return [
    // Retención de los avisos de la campana (hito 6A, §2), por antigüedad del aviso (created_at).
    'prune_read_after_days' => 90,
    'prune_all_after_days' => 180,
];
