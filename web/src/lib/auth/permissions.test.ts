import { hasAny } from './permissions'

describe('hasAny', () => {
  const perms = ['users.view', 'centers.view']

  it('sin requisito siempre permite', () => {
    expect(hasAny(perms)).toBe(true)
    expect(hasAny(perms, [])).toBe(true)
  })

  it('comprueba un permiso o cualquiera de una lista', () => {
    expect(hasAny(perms, 'users.view')).toBe(true)
    expect(hasAny(perms, 'roles.manage')).toBe(false)
    expect(hasAny(perms, ['roles.manage', 'centers.view'])).toBe(true)
  })
})
