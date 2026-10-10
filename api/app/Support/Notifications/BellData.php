<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\User;
use InvalidArgumentException;

/**
 * Forma única del `data` de un aviso (hito 6A, §4.1). Los textos se generan en español al crear el aviso y no llevan
 * datos de salud, contraseñas ni tokens.
 */
final class BellData
{
    /**
     * @param  array{id: int, name: string}|null  $actor
     * @param  array{type: string, id: int}|null  $subject
     * @return array{kind: string, title: string, body: string, url: string, actor: array{id: int, name: string}|null, subject: array{type: string, id: int}|null}
     */
    public static function make(string $kind, string $title, string $body, string $url, ?array $actor, ?array $subject): array
    {
        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            throw new InvalidArgumentException("La url de un aviso debe ser una ruta interna de la web: «{$url}».");
        }

        return [
            'kind' => $kind,
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'actor' => $actor,
            'subject' => $subject,
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    public static function actor(User $user): array
    {
        return ['id' => $user->id, 'name' => trim($user->name.' '.$user->last_name)];
    }
}
