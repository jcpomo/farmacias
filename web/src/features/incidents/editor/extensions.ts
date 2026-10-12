import type { AnyExtension } from '@tiptap/core'
import Mention, { type MentionOptions } from '@tiptap/extension-mention'
import StarterKit from '@tiptap/starter-kit'

export type MentionSuggestion = MentionOptions['suggestion']

/**
 * Extensiones del editor y de la vista de solo lectura (spec §6.3): StarterKit reducido a lo que admite el saneado de
 * la API (párrafos, saltos de línea, negrita, cursiva, listas y enlaces) y menciones. Sin títulos, citas, código,
 * tachado, subrayado ni líneas: lo que no se puede escribir tampoco se pinta al leer.
 */
export function richTextExtensions(suggestion?: MentionSuggestion): AnyExtension[] {
  return [
    StarterKit.configure({
      heading: false,
      blockquote: false,
      code: false,
      codeBlock: false,
      horizontalRule: false,
      strike: false,
      underline: false,
      trailingNode: false,
      link: {
        openOnClick: false,
        autolink: true,
        defaultProtocol: 'https',
        HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer' },
        // La misma lista blanca que la API: un enlace `javascript:`, `data:` o `//host` se queda en texto.
        isAllowedUri: url => SAFE_LINK.test(url),
      },
    }),
    // La marca que reconoce la API: <span data-type="mention" data-id="7" data-label="Luis Gil">@Luis Gil</span>.
    Mention.configure({
      HTMLAttributes: { class: 'mention' },
      renderText: ({ node }) => `@${String(node.attrs.label ?? node.attrs.id)}`,
      ...(suggestion ? { suggestion } : {}),
    }),
  ]
}

/** `https://`, `http://` o `mailto:`: lo único que la API conserva en un enlace. */
export const SAFE_LINK = /^(https?:\/\/\S+|mailto:\S+@\S+)$/i

/** Un email sin esquema (`ana@gesfar.es`): sin espacios, sin `/` ni `:`, con una sola @ y un punto en el dominio. */
const BARE_EMAIL = /^[^\s@/:]+@[^\s@/:]+\.[^\s@/:]+$/

/**
 * Dirección escrita en el diálogo de enlace → `href`, o `null` si no es válida. `www.x.es` pasa a `https://www.x.es` y
 * un email suelto (`ana@gesfar.es`) a `mailto:ana@gesfar.es`.
 */
export function normalizeLink(value: string): string | null {
  const trimmed = value.trim()

  // `//host` y rutas relativas no son http(s) ni mailto: no se completan con https.
  if (trimmed === '' || trimmed.startsWith('/')) return null

  const hasScheme = /^[a-z][a-z0-9+.-]*:/i.test(trimmed)
  // Una @ antes de la primera `/` es un email (o un `usuario@host` que no se completa); detrás, parte de la ruta.
  const looksLikeEmail = !hasScheme && trimmed.split('/')[0].includes('@')
  if (looksLikeEmail) return BARE_EMAIL.test(trimmed) ? `mailto:${trimmed}` : null

  const href = hasScheme ? trimmed : `https://${trimmed}`

  return SAFE_LINK.test(href) ? href : null
}
