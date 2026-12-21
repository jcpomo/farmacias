// @vitest-environment node
import { CLIENT_IP_HEADER, clientIpFrom, forwardedClientHeaders, PROXY_SECRET_HEADER } from './internalProxy'

const SECRET = 'a'.repeat(64)

describe('clientIpFrom', () => {
  it('toma X-Real-Ip (la pone Traefik) antes que X-Forwarded-For', () => {
    expect(clientIpFrom({ 'x-real-ip': '83.45.10.2', 'x-forwarded-for': '1.1.1.1, 2.2.2.2' })).toBe('83.45.10.2')
    expect(clientIpFrom(new Headers({ 'X-Real-Ip': '83.45.10.2' }))).toBe('83.45.10.2')
  })

  it('sin X-Real-Ip, el último salto de X-Forwarded-For', () => {
    expect(clientIpFrom({ 'x-forwarded-for': '1.1.1.1, 83.45.10.2 ' })).toBe('83.45.10.2')
    expect(clientIpFrom({ 'X-Forwarded-For': ['1.1.1.1', '90.1.2.3'] })).toBe('90.1.2.3')
  })

  it('sin ninguna, null', () => {
    expect(clientIpFrom({})).toBeNull()
    expect(clientIpFrom({ 'x-forwarded-for': ' , ' })).toBeNull()
  })
})

describe('forwardedClientHeaders', () => {
  it('con el secreto envía la IP del navegador y el secreto', () => {
    expect(forwardedClientHeaders({ 'x-real-ip': '83.45.10.2' }, { INTERNAL_PROXY_SECRET: SECRET })).toEqual({
      [CLIENT_IP_HEADER]: '83.45.10.2',
      [PROXY_SECRET_HEADER]: SECRET,
    })
  })

  it('sin secreto (local) o sin IP no envía nada', () => {
    expect(forwardedClientHeaders({ 'x-real-ip': '83.45.10.2' }, {})).toEqual({})
    expect(forwardedClientHeaders({ 'x-real-ip': '83.45.10.2' }, { INTERNAL_PROXY_SECRET: ' ' })).toEqual({})
    expect(forwardedClientHeaders({}, { INTERNAL_PROXY_SECRET: SECRET })).toEqual({})
    expect(forwardedClientHeaders(undefined, { INTERNAL_PROXY_SECRET: SECRET })).toEqual({})
  })
})
