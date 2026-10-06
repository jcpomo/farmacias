<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DemoRequestStatus;
use Database\Factories\DemoRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property DemoRequestStatus $status
 * @property Carbon $privacy_accepted_at
 */
class DemoRequest extends Model
{
    /** @use HasFactory<DemoRequestFactory> */
    use HasFactory;

    protected $fillable = ['contact_name', 'pharmacy_name', 'email', 'phone', 'province', 'num_pharmacies', 'message', 'internal_notes'];

    protected function casts(): array
    {
        return [
            'status' => DemoRequestStatus::class,
            'privacy_accepted_at' => 'datetime',
            'num_pharmacies' => 'integer',
        ];
    }
}
