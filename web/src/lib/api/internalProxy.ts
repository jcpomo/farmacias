/**
 * IP del navegador en las llamadas del servidor de Next a la API (hito 8). El login y el segundo paso los hacen los
 * `authorize` de next-auth desde el servidor, así que la API vería siempre la IP del contenedor `web` y sus limitadores
 * por IP serían globales. Con `INTERNAL_PROXY_SECRET` (el mismo valor en la API), cada llamada lleva la IP del
 * navegador y el secreto; la API solo acepta la IP si el secreto coincide (`App\Support\Http\ClientIp`).
 *
 * Solo en el servidor: el secreto nunca va al navegador. Sin alias `@/`: lo importa `reportServerError.ts`.
 */

export const CLIENT_IP_HEADER = 'X-Gesfar-Client-Ip'
export const PROXY_SECRET_HEADER = 'X-Gesfar-Proxy-Secret'

type HeaderValue = string | string[] | undefined | null
export type IncomingHeaders = Record<string, HeaderValue> | Headers
type Env = Record<string, string | undefined>

function header(headers: IncomingHeaders, name: string): string | null {
  if (typeof Headers !== 'undefined' && headers instanceof Headers) return headers.get(name)

  const entry = Object.entries(headers as Record<string, HeaderValue>).find(([key]) => key.toLowerCase() === name)
  const value = entry?.[1]

  if (Array.isArray(value)) return value.join(', ')

  return typeof value === 'string' ? value : null
}

/**
 * IP del navegador: `X-Real-Ip`, que Traefik siempre sobrescribe con la de la conexión; si no está, el último salto de
 * `X-Forwarded-For` (el que añadió el último proxy). Sin ninguna de las dos (local sin proxy), `null`.
 */
export function clientIpFrom(headers: IncomingHeaders): string | null {
  const realIp = header(headers, 'x-real-ip')?.trim()

  if (realIp) return realIp

  const hops = (header(headers, 'x-forwarded-for') ?? '')
    .split(',')
    .map(hop => hop.trim())
    .filter(Boolean)

  return hops.at(-1) ?? null
}

/** Cabeceras para la API; vacías sin `INTERNAL_PROXY_SECRET` (local) o sin IP del navegador. */
export function forwardedClientHeaders(
  headers: IncomingHeaders | undefined,
  env: Env = process.env
): Record<string, string> {
  const secret = env.INTERNAL_PROXY_SECRET?.trim()
  const ip = headers ? clientIpFrom(headers) : null

  if (!secret || !ip) return {}

  return { [CLIENT_IP_HEADER]: ip, [PROXY_SECRET_HEADER]: secret }
}
