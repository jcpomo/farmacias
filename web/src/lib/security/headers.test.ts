import { buildCsp, requireApiUrl, SECURITY_HEADERS } from './headers'

function directives(csp: string): Map<string, string[]> {
  return new Map(
    csp.split('; ').map(entry => {
      const [name, ...sources] = entry.split(' ')

      return [name, sources]
    })
  )
}

describe('buildCsp', () => {
  const base = { nonce: 'abc123', apiUrl: 'https://api.gesfar.test/api', isDev: false }

  it('permite la API, Turnstile, Stripe, las teselas y el bucket, y nada más', () => {
    const csp = directives(buildCsp({ ...base, filesOrigin: 'https://files.s3.eu-south-2.amazonaws.com/' }))

    expect(csp.get('default-src')).toEqual(["'self'"])
    expect(csp.get('script-src')).toEqual([
      "'self'",
      "'nonce-abc123'",
      "'strict-dynamic'",
      'https://challenges.cloudflare.com',
    ])
    expect(csp.get('connect-src')).toEqual([
      "'self'",
      'https://api.gesfar.test',
      'https://challenges.cloudflare.com',
      'https://api.stripe.com',
    ])
    expect(csp.get('img-src')).toEqual([
      "'self'",
      'data:',
      'blob:',
      'https://tile.openstreetmap.org',
      'https://api.gesfar.test',
      'https://files.s3.eu-south-2.amazonaws.com',
    ])
    expect(csp.get('frame-src')).toEqual([
      'https://challenges.cloudflare.com',
      'https://js.stripe.com',
      'https://checkout.stripe.com',
    ])
    expect(csp.get('style-src')).toEqual(["'self'", "'unsafe-inline'"])
    expect(csp.get('object-src')).toEqual(["'none'"])
    expect(csp.get('frame-ancestors')).toEqual(["'none'"])
    expect(csp.has('upgrade-insecure-requests')).toBe(true)
  })

  it('en desarrollo admite eval y la recarga en caliente; con la API en http no fuerza https', () => {
    const csp = directives(buildCsp({ ...base, apiUrl: 'http://localhost:8001/api', isDev: true }))

    expect(csp.get('script-src')).toContain("'unsafe-eval'")
    expect(csp.get('connect-src')).toContain('ws:')
    expect(csp.get('connect-src')).toContain('http://localhost:8001')
    expect(csp.has('upgrade-insecure-requests')).toBe(false)
  })

  it('en producción no admite eval ni orígenes repetidos', () => {
    const csp = buildCsp({ ...base, filesOrigin: 'https://api.gesfar.test' })

    expect(csp).not.toContain('unsafe-eval')
    expect(
      directives(csp)
        .get('img-src')
        ?.filter(source => source === 'https://api.gesfar.test')
    ).toHaveLength(1)
  })
})

describe('requireApiUrl', () => {
  it('devuelve la URL si es http(s)', () => {
    expect(requireApiUrl({ NEXT_PUBLIC_API_URL: 'https://api.gesfar.test/api' })).toBe('https://api.gesfar.test/api')
  })

  it('falla sin ella, vacía, mal formada o con otro protocolo', () => {
    expect(() => requireApiUrl({})).toThrow(/Falta NEXT_PUBLIC_API_URL/)
    expect(() => requireApiUrl({ NEXT_PUBLIC_API_URL: '  ' })).toThrow(/Falta NEXT_PUBLIC_API_URL/)
    expect(() => requireApiUrl({ NEXT_PUBLIC_API_URL: 'api.gesfar.test' })).toThrow(/no es una URL válida/)
    expect(() => requireApiUrl({ NEXT_PUBLIC_API_URL: 'ftp://api.gesfar.test' })).toThrow(/https:\/\//)
  })
})

describe('SECURITY_HEADERS', () => {
  it('HSTS de un año con subdominios y sin preload', () => {
    const hsts = SECURITY_HEADERS.find(header => header.key === 'Strict-Transport-Security')

    expect(hsts?.value).toBe('max-age=31536000; includeSubDomains')
  })

  it('nosniff y referrer de la spec', () => {
    expect(SECURITY_HEADERS).toContainEqual({ key: 'X-Content-Type-Options', value: 'nosniff' })
    expect(SECURITY_HEADERS).toContainEqual({ key: 'Referrer-Policy', value: 'strict-origin-when-cross-origin' })
  })
})
