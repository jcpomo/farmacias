import { authCookies, secureCookies } from './cookies'

describe('authCookies', () => {
  it('en http (local) los nombres llevan el prefijo gesfar. sin __Secure-/__Host- y secure: false', () => {
    const cookies = authCookies(false)

    expect(cookies.sessionToken.name).toBe('gesfar.session-token')
    expect(cookies.callbackUrl.name).toBe('gesfar.callback-url')
    expect(cookies.csrfToken.name).toBe('gesfar.csrf-token')
    for (const cookie of Object.values(cookies))
      expect(cookie.options).toEqual({ httpOnly: true, sameSite: 'lax', path: '/', secure: false })
  })

  it('en https usa los prefijos de next-auth (__Secure-, y __Host- en el CSRF) y secure: true', () => {
    const cookies = authCookies(true)

    expect(cookies.sessionToken.name).toBe('__Secure-gesfar.session-token')
    expect(cookies.callbackUrl.name).toBe('__Secure-gesfar.callback-url')
    expect(cookies.csrfToken.name).toBe('__Host-gesfar.csrf-token')
    for (const cookie of Object.values(cookies))
      expect(cookie.options).toEqual({ httpOnly: true, sameSite: 'lax', path: '/', secure: true })
  })

  it('solo define las cookies que usa el login con credenciales (sin pkce, state ni nonce de OAuth)', () => {
    expect(Object.keys(authCookies(false)).sort()).toEqual(['callbackUrl', 'csrfToken', 'sessionToken'])
  })
})

describe('secureCookies', () => {
  it('sigue a NEXTAUTH_URL como next-auth; sin ella, en Vercel es https', () => {
    expect(secureCookies({ NEXTAUTH_URL: 'https://app.gesfar.es' })).toBe(true)
    expect(secureCookies({ NEXTAUTH_URL: 'http://localhost:3000' })).toBe(false)
    expect(secureCookies({ NEXTAUTH_URL: 'http://localhost:3000', VERCEL: '1' })).toBe(false)
    expect(secureCookies({ VERCEL: '1' })).toBe(true)
    expect(secureCookies({})).toBe(false)
  })
})
