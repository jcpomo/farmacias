// @vitest-environment node
import { NextRequest } from 'next/server'

import { proxy } from './proxy'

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

  it('cada petición lleva un nonce distinto', () => {
    const first = nonceOf(proxy(new NextRequest('http://localhost:3000/')).headers.get('Content-Security-Policy'))
    const second = nonceOf(proxy(new NextRequest('http://localhost:3000/')).headers.get('Content-Security-Policy'))

    expect(first).not.toBe(second)
  })
})
