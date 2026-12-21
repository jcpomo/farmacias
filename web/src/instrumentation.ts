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
