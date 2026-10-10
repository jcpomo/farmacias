<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Avisos de un usuario (hito 6A, §4.2). Cada usuario solo accede a los suyos: el de otro usuario o de otro cliente no
 * se encuentra (404). El scope de cliente de Notification se suma al filtro por destinatario.
 */
final class NotificationInbox
{
    /**
     * @return Builder<Notification>
     */
    public function forUser(User $user): Builder
    {
        return Notification::query()->whereMorphedTo('notifiable', $user);
    }

    public function unreadCount(User $user): int
    {
        return $this->forUser($user)->whereNull('read_at')->count();
    }

    public function find(User $user, string $id): Notification
    {
        return $this->forUser($user)->whereKey($id)->firstOrFail();
    }

    /**
     * Idempotente: un aviso ya leído conserva su read_at.
     */
    public function markAsRead(User $user, string $id): Notification
    {
        $notification = $this->find($user, $id);
        $notification->markAsRead();

        return $notification;
    }

    /**
     * Devuelve cuántos no leídos se han marcado (0 si no quedaba ninguno).
     */
    public function markAllAsRead(User $user): int
    {
        return $this->forUser($user)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function delete(User $user, string $id): void
    {
        $this->find($user, $id)->delete();
    }
}
