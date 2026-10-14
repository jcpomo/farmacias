import { act, render, screen } from '@testing-library/react'

import { es } from '@/i18n/es'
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
})
