<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\User;
use InvalidArgumentException;

/**
 * Preferencias de email por grupos (hito 6A, §2 y §4.1). Solo afectan al email: la campana recibe siempre. Es el único
 * sitio que decide si un aviso sale por email (lo usan los via()). Los emails de seguridad no pasan por aquí.
 */
final class NotificationPreferences
{
    public const SHIPMENTS = 'shipments';

    public const BILLING = 'billing';

    public const GROUPS = [self::SHIPMENTS, self::BILLING];

    public static function wantsMail(User $user, string $group): bool
    {
        if (! in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException("Grupo de avisos desconocido: {$group}.");
        }

        // Por defecto, todo activado: solo un false explícito lo desactiva.
        return ($user->notification_preferences[$group] ?? true) !== false;
    }

    /**
     * Lo que devuelve GET /me/notification-preferences: billing no aplica (null) a quien no es Titular.
     *
     * @return array{shipments: bool, billing: bool|null}
     */
    public static function forUser(User $user): array
    {
        return [
            'shipments' => self::wantsMail($user, self::SHIPMENTS),
            'billing' => $user->isOwner() ? self::wantsMail($user, self::BILLING) : null,
        ];
    }

    /**
     * Guarda los dos grupos; billing solo lo cambia un Titular (a los demás se les conserva lo guardado).
     *
     * @param  array{shipments?: bool, billing?: bool}  $changes
     */
    public static function update(User $user, array $changes): void
    {
        $preferences = [
            self::SHIPMENTS => self::wantsMail($user, self::SHIPMENTS),
            self::BILLING => self::wantsMail($user, self::BILLING),
        ];

        if (array_key_exists(self::SHIPMENTS, $changes)) {
            $preferences[self::SHIPMENTS] = (bool) $changes[self::SHIPMENTS];
        }

        if (array_key_exists(self::BILLING, $changes) && $user->isOwner()) {
            $preferences[self::BILLING] = (bool) $changes[self::BILLING];
        }

        $user->forceFill(['notification_preferences' => $preferences])->save();
    }
}
