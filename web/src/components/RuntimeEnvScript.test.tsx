import { renderToStaticMarkup } from 'react-dom/server'

import { RuntimeEnvScript } from './RuntimeEnvScript'

afterEach(() => vi.unstubAllEnvs())

describe('RuntimeEnvScript', () => {
  it('pinta las variables públicas del servidor con el nonce de la CSP', () => {
    vi.stubEnv('API_URL', 'https://api.gesfar.test/api')
    vi.stubEnv('TURNSTILE_SITE_KEY', '0xSITE')
    vi.stubEnv('APP_RELEASE', 'abc123')
    vi.stubEnv('NEXTAUTH_SECRET', 'secreto')

    const html = renderToStaticMarkup(<RuntimeEnvScript nonce="n0nce" />)

    expect(html).toContain('nonce="n0nce"')
    expect(html).toContain('window.__GESFAR_ENV__=')
    expect(html).toContain('https://api.gesfar.test/api')
    expect(html).toContain('0xSITE')
    expect(html).toContain('abc123')
    expect(html).not.toContain('secreto')
  })

  it('un valor con </script> no cierra la etiqueta', () => {
    vi.stubEnv('APP_RELEASE', '</script><script>alert(1)</script>')

    const html = renderToStaticMarkup(<RuntimeEnvScript nonce="n" />)

    expect(html.match(/<\/script>/g)).toHaveLength(1)
  })
})
