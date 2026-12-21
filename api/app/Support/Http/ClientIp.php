<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\Request;

/**
 * IP del navegador para limitadores y auditoría (hito 8). El login y el segundo paso los hace el servidor de Next (los
 * `authorize` de next-auth), así que la API ve siempre la IP del contenedor `web`. Ese servidor reenvía la IP del
 * navegador en CLIENT_IP_HEADER junto con el secreto compartido `INTERNAL_PROXY_SECRET` en SECRET_HEADER.
 *
 * Solo se acepta si el secreto está configurado, coincide (`hash_equals`) y la cabecera es una IP válida; en cualquier
 * otro caso, `$request->ip()` (que ya respeta TRUSTED_PROXIES; null fuera de una petición). Sin secreto (local,
 * pruebas) nada cambia.
 */
final class ClientIp
{
    public const CLIENT_IP_HEADER = 'X-Gesfar-Client-Ip';

    public const SECRET_HEADER = 'X-Gesfar-Proxy-Secret';

    public static function for(Request $request): ?string
    {
        $fallback = $request->ip();
        $secret = config('gesfar.app.internal_proxy_secret');

        if (! is_string($secret) || $secret === '') {
            return $fallback;
        }

        $sent = $request->headers->get(self::SECRET_HEADER);
        if (! is_string($sent) || ! hash_equals($secret, $sent)) {
            return $fallback;
        }

        $ip = trim((string) $request->headers->get(self::CLIENT_IP_HEADER, ''));

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : $fallback;
    }

    /** Clave de limitador: la IPv4 tal cual y la IPv6 por su /64 (una conexión doméstica tiene el /64 entero). */
    public static function bucket(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $packed = inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }

        $prefix = inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8));

        return ($prefix === false ? $ip : $prefix).'/64';
    }
}
