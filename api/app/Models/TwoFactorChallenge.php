<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Reto del login en dos pasos (hito 7, §4.1): token opaco de un solo uso, 5 minutos, ligado al usuario. Solo se guarda
 * el hash SHA-256 del token. Lo gestiona App\Services\Auth\TwoFactorChallenges.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property string $device_name
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 */
final class TwoFactorChallenge extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
