import type { NextConfig } from 'next'
import { PHASE_PRODUCTION_BUILD } from 'next/constants'

import { requireApiUrl, SECURITY_HEADERS } from './src/lib/security/headers'

export default function nextConfig(phase: string): NextConfig {
  // La URL de la API se incrusta al compilar: sin ella la web apuntaría a localhost en producción. `next typegen`
  // (`pnpm typecheck`) carga la configuración con la misma fase y no compila nada: ahí no se exige.
  if (phase === PHASE_PRODUCTION_BUILD && !process.argv.includes('typegen')) requireApiUrl(process.env)

  return {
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
