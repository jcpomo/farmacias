/**
 * Cabeceras de seguridad de la web (hito 7, spec §4.6). Sin alias `@/`: este archivo lo importa también
 * `next.config.ts`, que Next carga fuera del empaquetador.
 */

export type HeaderEntry = { key: string; value: string }

/** Cabeceras fijas de todas las páginas (`next.config.ts`). La CSP va aparte: lleva un nonce por petición (`proxy.ts`). */
export const SECURITY_HEADERS: readonly HeaderEntry[] = [
  { key: 'X-Frame-Options', value: 'DENY' },
  { key: 'X-Content-Type-Options', value: 'nosniff' },
  { key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' },
  { key: 'Permissions-Policy', value: 'camera=(), microphone=(), geolocation=(), payment=(), usb=()' },
  // Sin `preload` (spec §4.6): se puede retirar si el dominio cambia.
  { key: 'Strict-Transport-Security', value: 'max-age=31536000; includeSubDomains' },
]

export const TURNSTILE_ORIGIN = 'https://challenges.cloudflare.com'
export const OSM_TILES_ORIGIN = 'https://tile.openstreetmap.org'
const STRIPE_API_ORIGIN = 'https://api.stripe.com'
const STRIPE_FRAME_ORIGINS = ['https://js.stripe.com', 'https://checkout.stripe.com']

export type CspOptions = {
  nonce: string
  /** `NEXT_PUBLIC_API_URL`: las peticiones a la API y las URL firmadas del disco local de archivos. */
  apiUrl: string
  /** Origen del bucket de archivos (URL firmadas de S3: fotos, avatares). Vacío en local. */
  filesOrigin?: string
  isDev: boolean
}

function originOf(url: string): string {
  return new URL(url).origin
}

let warnedFilesOrigin = false

/** Origen http(s) de `FILES_ORIGIN`; un valor mal formado o de otro esquema se ignora (aviso una sola vez). */
function filesOriginOf(value: string | undefined): string[] {
  if (!value) return []

  try {
    const url = new URL(value)

    if (url.protocol === 'https:' || url.protocol === 'http:') return [url.origin]
  } catch {
    // se trata igual que un esquema no admitido
  }

  if (!warnedFilesOrigin) {
    warnedFilesOrigin = true
    console.warn('FILES_ORIGIN ignorada: debe ser una URL http(s) (p. ej. https://bucket.s3.eu-south-2.amazonaws.com).')
  }

  return []
}

/**
 * CSP de la spec §4.6. Next exige el nonce para sus scripts en línea; `'strict-dynamic'` deja cargar los que esos
 * scripts añaden (trozos de Next y el de Turnstile). Los estilos en línea (Emotion, Leaflet) necesitan
 * `'unsafe-inline'`: un nonce en `style-src` lo anularía.
 */
export function buildCsp({ nonce, apiUrl, filesOrigin, isDev }: CspOptions): string {
  const api = originOf(apiUrl)
  const files = filesOriginOf(filesOrigin)
  const directives: [string, string[]][] = [
    ['default-src', ["'self'"]],
    [
      'script-src',
      ["'self'", `'nonce-${nonce}'`, "'strict-dynamic'", TURNSTILE_ORIGIN, ...(isDev ? ["'unsafe-eval'"] : [])],
    ],
    ['style-src', ["'self'", "'unsafe-inline'"]],
    ['img-src', ["'self'", 'data:', 'blob:', OSM_TILES_ORIGIN, api, ...files]],
    ['font-src', ["'self'"]],
    ['connect-src', ["'self'", api, TURNSTILE_ORIGIN, STRIPE_API_ORIGIN, ...(isDev ? ['ws:'] : [])]],
    ['frame-src', [TURNSTILE_ORIGIN, ...STRIPE_FRAME_ORIGINS]],
    ['object-src', ["'none'"]],
    ['base-uri', ["'self'"]],
    ['form-action', ["'self'"]],
    ['frame-ancestors', ["'none'"]],
  ]
  const policy = directives.map(([name, sources]) => `${name} ${[...new Set(sources)].join(' ')}`)

  // Con la API en https (staging y producción) nada debe cargarse por http.
  if (api.startsWith('https://')) policy.push('upgrade-insecure-requests')

  return policy.join('; ')
}

/** El build de producción falla sin `NEXT_PUBLIC_API_URL` (spec §4.6): Next la incrusta en el código al compilar. */
export function requireApiUrl(env: Record<string, string | undefined>): string {
  const value = env.NEXT_PUBLIC_API_URL?.trim()

  if (!value) {
    throw new Error(
      'Falta NEXT_PUBLIC_API_URL: la web no se construye sin la URL de la API (p. ej. https://api.<dominio>/api).'
    )
  }

  let url: URL
  try {
    url = new URL(value)
  } catch {
    throw new Error(`NEXT_PUBLIC_API_URL no es una URL válida: «${value}».`)
  }

  if (url.protocol !== 'https:' && url.protocol !== 'http:') {
    throw new Error(`NEXT_PUBLIC_API_URL debe empezar por https:// (o http:// en local): «${value}».`)
  }

  return value
}
