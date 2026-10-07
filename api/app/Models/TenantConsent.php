<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tabla de plataforma: consentimiento del alta autónoma (sin scope de cliente).
 */
class TenantConsent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['terms_accepted_at' => 'datetime', 'privacy_accepted_at' => 'datetime'];
    }
}
