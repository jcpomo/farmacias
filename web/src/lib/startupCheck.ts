import { validateApiUrl } from './runtimeEnv'

/**
 * Comprobación de arranque del servidor Node (spec §4.2): en producción la web no arranca sin una `API_URL` válida. No
 * se hace al compilar (`next build`).
 *
 * Next solo registra un error de `register()` y sigue sirviendo (todo con 500): se termina el proceso para que el
 * contenedor no quede «en marcha» y Dokploy muestre el fallo.
 */
export function checkStartup(env: Record<string, string | undefined> = process.env): void {
  if (env.NODE_ENV !== 'production' || env.NEXT_PHASE === 'phase-production-build') return

  try {
    validateApiUrl(env)
  } catch (error) {
    console.error(error instanceof Error ? error.message : error)
    process.exit(1)
  }
}
