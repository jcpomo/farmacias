import { NextResponse, type NextRequest } from 'next/server'

import { apiUrl } from '@/lib/api/url'
import { buildCsp } from '@/lib/security/headers'

/**
 * CSP con un nonce nuevo en cada petición (spec §4.6): Next lo lee de la cabecera de la petición y lo pone en sus
 * scripts. Solo cabeceras: la protección de las páginas sigue en los layouts de servidor.
 */
export function proxy(request: NextRequest) {
  const nonce = Buffer.from(crypto.randomUUID()).toString('base64')
  const csp = buildCsp({
    nonce,
    apiUrl: apiUrl(),
    filesOrigin: process.env.FILES_ORIGIN,
    isDev: process.env.NODE_ENV === 'development',
  })

  const headers = new Headers(request.headers)
  headers.set('x-nonce', nonce)
  headers.set('Content-Security-Policy', csp)

  const response = NextResponse.next({ request: { headers } })
  response.headers.set('Content-Security-Policy', csp)

  return response
}

export const config = {
  matcher: [
    {
      // Ni las rutas de next-auth (JSON) ni los estáticos; tampoco los prefetch de `next/link`.
      source: '/((?!api/|api$|_next/static|_next/image|favicon.ico).*)',
      missing: [
        { type: 'header', key: 'next-router-prefetch' },
        { type: 'header', key: 'purpose', value: 'prefetch' },
      ],
    },
  ],
}
