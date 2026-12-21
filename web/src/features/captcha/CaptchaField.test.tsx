import { act, render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
import { TURNSTILE_TEST_SITE_KEY } from '@/lib/runtimeEnv'
import { fakeTurnstile } from '@/test/turnstile'

import { CaptchaField } from './CaptchaField'

describe('CaptchaField', () => {
  it('entrega el token, lo anula al caducar y un widget nuevo (otra key) da otro', () => {
    const onToken = vi.fn()
    const { rerender } = render(<CaptchaField key={0} onToken={onToken} />)

    expect(onToken).toHaveBeenLastCalledWith('captcha-ok')

    act(() => fakeTurnstile.expire())
    expect(onToken).toHaveBeenLastCalledWith(null)

    rerender(<CaptchaField key={1} onToken={onToken} />)
    expect(onToken).toHaveBeenLastCalledWith('captcha-ok-2')
  })

  it('muestra el error asociado al grupo', () => {
    render(<CaptchaField onToken={vi.fn()} error={es.captcha.required} />)

    expect(screen.getByRole('group', { name: es.captcha.label })).toHaveAccessibleDescription(es.captcha.required)
    expect(screen.getByRole('alert')).toHaveTextContent(es.captcha.required)
  })

  it('usa la clave de la configuración en ejecución y, sin ella, la de pruebas de Cloudflare', () => {
    const { unmount } = render(<CaptchaField onToken={vi.fn()} />)
    expect(screen.getByTestId('turnstile')).toHaveAttribute('data-sitekey', TURNSTILE_TEST_SITE_KEY)
    unmount()

    window.__GESFAR_ENV__ = { apiUrl: 'https://api.gesfar.test/api', turnstileSiteKey: '0xREAL', release: null }
    try {
      render(<CaptchaField onToken={vi.fn()} />)
      expect(screen.getByTestId('turnstile')).toHaveAttribute('data-sitekey', '0xREAL')
    } finally {
      delete window.__GESFAR_ENV__
    }
  })
})
