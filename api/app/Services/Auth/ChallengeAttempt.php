<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;

/**
 * Resultado de canjear un reto: ok (con usuario y dispositivo), invalid (código incorrecto) o expired (reto inexistente,
 * caducado, agotado, ya usado o de un usuario que ya no tiene la verificación).
 */
final readonly class ChallengeAttempt
{
    public const OK = 'ok';

    public const INVALID = 'invalid';

    public const EXPIRED = 'expired';

    public const LOCKED = 'locked';

    private function __construct(
        public string $status,
        public ?User $user = null,
        public ?string $deviceName = null,
    ) {}

    public static function ok(User $user, string $deviceName): self
    {
        return new self(self::OK, $user, $deviceName);
    }

    public static function invalid(User $user): self
    {
        return new self(self::INVALID, $user);
    }

    /** El usuario superó el límite de códigos fallidos entre todos sus retos. */
    public static function locked(User $user): self
    {
        return new self(self::LOCKED, $user);
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED);
    }
}
