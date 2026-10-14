import { isPublicPath } from './publicPaths'

describe('isPublicPath', () => {
  it('reconoce las páginas de (public)', () => {
    expect(isPublicPath('/registro')).toBe(true)
    expect(isPublicPath(`/invitacion-centro/${'a'.repeat(64)}`)).toBe(true)
    expect(isPublicPath('/legal/privacidad')).toBe(true)
  })

  it('no confunde rutas parecidas ni las de la aplicación', () => {
    expect(isPublicPath('/registros')).toBe(false)
    expect(isPublicPath('/perfil')).toBe(false)
    expect(isPublicPath('/')).toBe(false)
    expect(isPublicPath(null)).toBe(false)
  })
})
