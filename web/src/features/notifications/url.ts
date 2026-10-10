import { safeCallbackUrl } from '@/lib/auth/safeCallbackUrl'

/**
 * `url` de un aviso → la misma ruta si es interna de la web, o `null` (externa, `//host`, `javascript:`, relativa sin
 * `/`, vacía…). Reutiliza la comprobación de `callbackUrl` del login. Nunca se abre una URL externa desde un aviso.
 */
export function internalPath(url: string | null | undefined): string | null {
  return typeof url === 'string' && safeCallbackUrl(url) === url ? url : null
}
