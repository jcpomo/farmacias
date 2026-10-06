import { safeCallbackUrl } from './safeCallbackUrl'

describe('safeCallbackUrl', () => {
  it.each([
    ['/', '/'],
    ['/platform/tenants', '/platform/tenants'],
    ['//evil.com', '/'],
    ['/\\evil.com', '/'],
    ['https://x.com', '/'],
    [['/a', '/b'], '/'],
    [undefined, '/'],
  ])('%j -> %s', (input, expected) => {
    expect(safeCallbackUrl(input)).toBe(expected)
  })
})
