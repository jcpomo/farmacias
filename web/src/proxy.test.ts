// @vitest-environment node
import { NextRequest } from 'next/server'

import { config, proxy } from './proxy'

function nonceOf(csp: string | null): string | undefined {
  return csp?.match(/'nonce-([^']+)'/)?.[1]
}

describe('proxy (CSP)', () => {
  it('pone la CSP con un nonce en la respuesta y se lo pasa a Next en la petición', () => {
    const response = proxy(new NextRequest('http://localhost:3000/login'))
    const csp = response.headers.get('Content-Security-Policy')
    const nonce = nonceOf(csp)

    expect(nonce).toBeTruthy()
    expect(response.headers.get('x-middleware-request-x-nonce')).toBe(nonce)
    expect(response.headers.get('x-middleware-request-content-security-policy')).toBe(csp)
  })

  it('la CSP permite la API de API_URL, leída en cada petición', () => {
    vi.stubEnv('API_URL', 'https://api.example.test/api')
    try {
      const csp = proxy(new NextRequest('http://localhost:3000/login')).headers.get('Content-Security-Policy') ?? ''

      expect(csp).toMatch(/connect-src [^;]*https:\/\/api\.example\.test/)
    } finally {
      vi.unstubAllEnvs()
    }

    const local = proxy(new NextRequest('http://localhost:3000/login')).headers.get('Content-Security-Policy') ?? ''
    expect(local).toMatch(/connect-src [^;]*http:\/\/localhost:8001/)
  })

  it('cada petición lleva un nonce distinto', () => {
    const first = nonceOf(proxy(new NextRequest('http://localhost:3000/')).headers.get('Content-Security-Policy'))
    const second = nonceOf(proxy(new NextRequest('http://localhost:3000/')).headers.get('Content-Security-Policy'))

    expect(first).not.toBe(second)
  })
})

describe('proxy (matcher)', () => {
  const source = new RegExp(`^${config.matcher[0].source}$`)

  it('excluye solo /api y /api/..., no cualquier ruta que empiece por «api»', () => {
    expect(source.test('/api')).toBe(false)
    expect(source.test('/api/auth/session')).toBe(false)
    expect(source.test('/apis')).toBe(true)
    expect(source.test('/api-docs')).toBe(true)
    expect(source.test('/login')).toBe(true)
  })
})
