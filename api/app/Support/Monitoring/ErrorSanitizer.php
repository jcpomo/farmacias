<?php

declare(strict_types=1);

namespace App\Support\Monitoring;

/**
 * Limpieza de lo que se guarda en error_reports (hito 8, §3.1 y §5): sin emails, IP, cadenas de consulta (también en
 * los mensajes y las pilas, p. ej. las URL de Guzzle) ni tokens de invitación. La usan ErrorReporter y el endpoint de
 * errores de la web.
 */
final class ErrorSanitizer
{
    public const MESSAGE_LIMIT = 1000;

    public const TRACE_LIMIT = 10000;

    public const PATH_LIMIT = 255;

    private const EMAIL = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';

    private const IPV4 = '/\b(?:\d{1,3}\.){3}\d{1,3}\b/';

    // IPv6 completa (8 grupos) o comprimida (con `::`), con al menos una cifra: así no se tocan horas (10:30:45) ni
    // llamadas estáticas (Foo::bar).
    private const IPV6 = '/(?<![\w:])(?=[0-9a-f:]*\d)(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?|::[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})(?![\w:])/i';

    // Cadena de consulta tras una URL o una ruta (`?q=…`), conservando `:línea:columna` de una pila: la misma regla que
    // QUERY_STRING de web/src/lib/monitoring/reportClientError.ts. Los `?` de las consultas SQL no van pegados a una ruta.
    private const QUERY_STRING = '~((?:https?://|/)[^\s?#\'")]*)\?[^\s\'")#]*?((?::\d+){1,2})?(?=[\s\'")#]|$)~';

    // Token de la invitación pública de centros: en la ruta de la API y en la de la web.
    private const INVITATION_TOKEN = '#(center-invitations|invitacion-centro)/[^/?\#\s)]+#';

    /** Solo la ruta: sin cadena de consulta ni fragmento, con el token de invitación sustituido por `[token]`. */
    public static function path(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $path = (string) preg_replace('/[?#].*$/s', '', $path);
        $path = '/'.ltrim(self::redact($path), '/');

        return mb_substr($path, 0, self::PATH_LIMIT);
    }

    /** Una línea, sin datos personales, como mucho MESSAGE_LIMIT caracteres. */
    public static function message(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', self::redact($message)));

        return $message === '' ? '(sin mensaje)' : mb_substr($message, 0, self::MESSAGE_LIMIT);
    }

    /** Texto de varias líneas (pilas): mismas sustituciones que el mensaje. */
    public static function text(string $text, int $limit = self::TRACE_LIMIT): string
    {
        return mb_substr(self::redact($text), 0, $limit);
    }

    /** Navegador y sistema («Chrome 120 / Windows»), nunca la cadena completa. */
    public static function userAgent(?string $userAgent): ?string
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return null;
        }

        $browser = 'Otro';
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Version' => 'Safari'] as $token => $name) {
            if (preg_match('#\b'.$token.'/(\d+)#', $userAgent, $match) === 1) {
                $browser = $name.' '.$match[1];
                break;
            }
        }
        if ($browser === 'Otro' && preg_match('#^([A-Za-z][\w.\-]*)/(\d+)#', $userAgent, $match) === 1) {
            $browser = mb_substr($match[1], 0, 40).' '.$match[2];
        }

        $system = match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Mac OS X') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };

        return $system === null ? $browser : "{$browser} / {$system}";
    }

    private static function redact(string $text): string
    {
        $text = (string) preg_replace(self::QUERY_STRING, '$1$2', $text);
        $text = (string) preg_replace(self::EMAIL, '[email]', $text);
        $text = (string) preg_replace(self::IPV4, '[ip]', $text);
        $text = (string) preg_replace(self::IPV6, '[ip]', $text);

        return (string) preg_replace(self::INVITATION_TOKEN, '$1/[token]', $text);
    }
}
