<?php

declare(strict_types=1);

namespace App\Support\Incidents;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * HTML de descripciones, comentarios y notas de resolución (hito 6B, §4.3). Lista blanca: p, br, strong, em, ul, ol,
 * li; a con href http(s) o mailto (target y rel forzados); span de mención (data-type, data-id, data-label), salvo en
 * las notas. Los elementos de BLOCKED se quitan conservando su texto; un span que no es una mención válida se
 * desenvuelve; todo lo demás (script, style, iframe, img…) se elimina con su contenido. La salida es la que se guarda
 * (cifrada) y la que se devuelve a la web.
 */
final class IncidentHtml
{
    /** Elementos que se quitan conservando su contenido (blockElement). */
    public const BLOCKED = [
        'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 's', 'u', 'del', 'ins', 'b', 'i',
        'sub', 'sup', 'small', 'mark', 'hr', 'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'font',
        'label', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'dl', 'dt', 'dd', 'figure', 'figcaption',
    ];

    private static ?HtmlSanitizer $rich = null;

    private static ?HtmlSanitizer $notes = null;

    /**
     * Descripción y comentarios: admite marcas de mención.
     */
    public static function sanitize(?string $html): string
    {
        return self::unwrapNonMentionSpans(trim(self::rich()->sanitize($html ?? '')));
    }

    /**
     * Notas de resolución: la misma lista blanca sin span (una marca de mención queda como texto).
     */
    public static function sanitizeNotes(?string $html): string
    {
        return trim(self::notes()->sanitize($html ?? ''));
    }

    /**
     * Sin texto visible (etiquetas vacías, espacios o &nbsp;). Una mención sola cuenta como texto.
     */
    public static function isBlank(string $sanitized): bool
    {
        $text = html_entity_decode(strip_tags($sanitized), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(str_replace("\u{00A0}", ' ', $text)) === '';
    }

    /**
     * Ids de las marcas <span data-type="mention" data-id="N"> de un HTML YA SANEADO (atributos con comillas dobles y
     * valores validados por MentionAttributeSanitizer), sin repetir y en orden de aparición.
     *
     * @return list<int>
     */
    public static function mentionIds(string $sanitized): array
    {
        preg_match_all('/<span\b([^>]*)>/i', $sanitized, $tags);
        $ids = [];

        foreach ($tags[1] as $attributes) {
            $map = self::attributes($attributes);

            if (self::isMention($map)) {
                $ids[] = (int) $map['data-id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Quita las etiquetas de los span que no son una mención válida y conserva su contenido. La salida del sanitizer
     * está bien formada, así que basta una pila para emparejar aperturas y cierres.
     */
    private static function unwrapNonMentionSpans(string $html): string
    {
        $parts = preg_split('/(<span\b[^>]*>|<\/span>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $output = '';
        $stack = [];

        foreach ($parts === false ? [] : $parts as $part) {
            if (preg_match('/^<span\b([^>]*)>$/i', $part, $match) === 1) {
                $keep = self::isMention(self::attributes($match[1]));
                $stack[] = $keep;
                $output .= $keep ? $part : '';

                continue;
            }

            if (strcasecmp($part, '</span>') === 0) {
                $output .= array_pop($stack) === true ? $part : '';

                continue;
            }

            $output .= $part;
        }

        return $output;
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(string $attributes): array
    {
        preg_match_all('/\b(data-[a-z]+)="([^"]*)"/', $attributes, $pairs, PREG_SET_ORDER);
        $map = [];

        foreach ($pairs as [, $name, $value]) {
            $map[$name] = $value;
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private static function isMention(array $attributes): bool
    {
        return ($attributes['data-type'] ?? null) === 'mention' && isset($attributes['data-id']);
    }

    private static function base(): HtmlSanitizerConfig
    {
        $config = (new HtmlSanitizerConfig)
            ->allowElement('p')
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('em')
            ->allowElement('ul')
            ->allowElement('ol')
            ->allowElement('li')
            ->allowElement('a', ['href'])
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            // El tamaño ya lo limita la validación (IncidentRules::MAX_HTML): nunca truncar en medio de una etiqueta.
            ->withMaxInputLength(-1);

        foreach (self::BLOCKED as $element) {
            $config = $config->blockElement($element);
        }

        return $config;
    }

    private static function rich(): HtmlSanitizer
    {
        return self::$rich ??= new HtmlSanitizer(
            self::base()
                ->allowElement('span', ['data-type', 'data-id', 'data-label'])
                ->withAttributeSanitizer(new MentionAttributeSanitizer)
        );
    }

    private static function notes(): HtmlSanitizer
    {
        return self::$notes ??= new HtmlSanitizer(self::base()->blockElement('span'));
    }
}
