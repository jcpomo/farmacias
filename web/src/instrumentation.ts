import type { Instrumentation } from 'next'

/**
 * Arranque del servidor. Solo en el runtime de Node (`process.exit` no existe en Edge): la importación dinámica deja
 * la comprobación fuera del paquete de Edge.
 */
export async function register(): Promise<void> {
  if (process.env.NEXT_RUNTIME === 'nodejs') {
    const { checkStartup } = await import('./lib/startupCheck')
    checkStartup()
  }
}

/**
 * Errores del servidor de Next (Node y Edge) a la API con `source: web-server` (spec §3.3). `reportServerError` nunca
 * lanza y corta el envío a los 3 s; el `try` cubre además un fallo al cargar el módulo.
 */
export const onRequestError: Instrumentation.onRequestError = async (error, request) => {
  try {
    const { reportServerError } = await import('./lib/monitoring/reportServerError')
    await reportServerError(error, request)
  } catch {
    // Un fallo al avisar no puede provocar otro.
  }
}
