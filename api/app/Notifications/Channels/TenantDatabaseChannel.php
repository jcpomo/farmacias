<?php

declare(strict_types=1);

namespace App\Notifications\Channels;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use LogicException;

/**
 * Canal database con cliente (hito 6A, §4.3): guarda el aviso con el tenant_id del contexto (fail-closed si no hay) y
 * rechaza un destinatario de otro cliente. Una fila por destinatario, nunca un insert masivo.
 */
final class TenantDatabaseChannel extends DatabaseChannel
{
    /**
     * @param  mixed  $notifiable
     */
    public function send($notifiable, Notification $notification): Model
    {
        // Se resuelve en cada envío: ChannelManager conserva el canal entre jobs y TenantContext es scoped.
        $tenantId = app(TenantContext::class)->id();

        if (! $notifiable instanceof User || $notifiable->tenant_id === null || (int) $notifiable->tenant_id !== $tenantId) {
            throw new LogicException('El aviso no corresponde al cliente del contexto.');
        }

        // El framework reparte un UUID v4 (aleatorio) por destinatario y no se puede fijar en la notificación (un id
        // preasignado sería el mismo para todos los destinatarios y chocaría en la clave primaria). Aquí se sustituye por
        // uno ordenado en el tiempo para que, a igual `created_at`, `ORDER BY id DESC` devuelva el más reciente primero.
        $model = $notifiable->notifications()->make([...$this->buildPayload($notifiable, $notification), 'id' => (string) Str::orderedUuid()]);
        $model->forceFill(['tenant_id' => $tenantId])->save();

        return $model;
    }
}
