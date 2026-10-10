import { internalPath } from './url'

describe('internalPath', () => {
  it.each([
    ['/albaranes/12', '/albaranes/12'],
    ['/suscripcion', '/suscripcion'],
    ['/albaranes/12?tab=temperaturas#x', '/albaranes/12?tab=temperaturas#x'],
    ['/', '/'],
  ])('%s es una ruta interna', (url, expected) => {
    expect(internalPath(url)).toBe(expected)
  })

  it.each([
    'https://otro.sitio/x',
    '//otro.sitio/x',
    '/\\otro.sitio',
    'javascript:alert(1)',
    'albaranes/12',
    '/\t/otro.sitio',
    '',
    null,
    undefined,
  ])('%j no lo es', url => {
    expect(internalPath(url)).toBeNull()
  })
})
