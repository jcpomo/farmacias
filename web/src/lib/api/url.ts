import { publicEnv } from '@/lib/runtimeEnv'

/**
 * URL de la API, leída en cada llamada (spec §4.2): `API_URL` en el servidor y `window.__GESFAR_ENV__` en el
 * navegador. Fuera de producción, sin la variable, la de local.
 */
export function apiUrl(): string {
  return publicEnv().apiUrl
}
