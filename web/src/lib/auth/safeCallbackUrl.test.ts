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
    ['/\t/evil.com', '/'],
    ['/\n/evil.com', '/'],
    ['/\r/evil.com', '/'],
    ['/%2F%2Fevil.com', '/%2F%2Fevil.com'],
    ['/platform/tenants?x=1#a', '/platform/tenants?x=1#a'],
  ])('%j -> %s', (input, expected) => {
    expect(safeCallbackUrl(input)).toBe(expected)
  })
})
