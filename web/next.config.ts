import type { NextConfig } from 'next'

import { SECURITY_HEADERS } from './src/lib/security/headers'

export default function nextConfig(): NextConfig {
  // La configuración (URL de la API, clave de Turnstile) se lee al arrancar, no al compilar (spec §4.2): la misma imagen
  // sirve staging y producción. `instrumentation.ts` impide arrancar en producción sin `API_URL`.
  return {
    output: 'standalone',
    poweredByHeader: false,
    async headers() {
      return [
        { source: '/:path*', headers: [...SECURITY_HEADERS] },
        // El token va en la URL de la invitación pública: ni Referer ni indexación.
        {
          source: '/invitacion-centro/:path*',
          headers: [
            { key: 'Referrer-Policy', value: 'no-referrer' },
            { key: 'X-Robots-Tag', value: 'noindex, nofollow' },
          ],
        },
      ]
    },
  }
}
