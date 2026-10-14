import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, fireEvent, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import { fakeTurnstile } from '@/test/turnstile'

import { SignupWizard } from './SignupWizard'

const get = vi.fn()
const post = vi.fn()
vi.mock('@/lib/api/client', () => ({
  publicApi: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
}))

function renderWizard() {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <SignupWizard />
    </QueryClientProvider>
  )
}

const pricing = {
  currency: 'eur',
  tax_percent: 21,
  unit_amounts: { pharmacies: 4900, centers: 2900, users: 990 },
  limits: { pharmacies: { min: 1, max: 50 }, centers: { min: 0, max: 200 }, users: { min: 1, max: 500 } },
}

async function fillAll() {
  await userEvent.click(screen.getByRole('button', { name: es.signup.next }))
  await userEvent.type(screen.getByLabelText(es.signup.tenantName), 'Farmacia Sol')
  await userEvent.type(screen.getByLabelText(es.signup.pharmacyName), 'Farmacia Sol Centro')
  await userEvent.click(screen.getByRole('button', { name: es.signup.next }))
  await userEvent.type(screen.getByLabelText(es.signup.ownerName), 'Ana')
  await userEvent.type(screen.getByLabelText(es.signup.ownerEmail), 'ana@sol.es')
  await userEvent.click(screen.getByLabelText(es.signup.acceptTerms))
  await userEvent.click(screen.getByLabelText(es.signup.acceptPrivacy))
  await userEvent.click(screen.getByRole('button', { name: es.signup.submit }))
}

describe('SignupWizard', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: pricing } })
    post.mockReset()
  })

  it('envía el alta con el plan y muestra la confirmación', async () => {
    post.mockResolvedValue({ data: { data: { message: 'Cuenta creada. Revisa tu email…' } } })
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(post).toHaveBeenCalledWith(
      '/public/signup',
      expect.objectContaining({
        plan: { pharmacies: 1, centers: 0, users: 1 },
        accept_terms: true,
        website: '',
        captcha_token: 'captcha-ok',
      })
    )
    expect(await screen.findByText('Cuenta creada. Revisa tu email…')).toBeInTheDocument()
    expect(screen.getByText(es.signup.doneTitle)).toBeVisible()
  })

  it('incluye el campo trampa oculto, fuera del tabulador y sin autocompletar, y lo envía', async () => {
    post.mockResolvedValue({ data: { data: { message: 'ok' } } })
    const { container } = renderWizard()
    await screen.findByTestId('plan-total')

    const trap = container.querySelector<HTMLInputElement>('input[name="website"]')!
    expect(trap).toHaveValue('')
    expect(trap).toHaveAttribute('tabindex', '-1')
    expect(trap).toHaveAttribute('autocomplete', 'off')
    expect(trap.closest('[aria-hidden="true"]')).not.toBeNull()
    expect(screen.queryByRole('textbox', { name: es.signup.website })).toBeNull()

    fireEvent.change(trap, { target: { value: 'http://spam.example' } })
    await fillAll()

    expect(post).toHaveBeenCalledWith('/public/signup', expect.objectContaining({ website: 'http://spam.example' }))
  })

  it('vuelve al paso del campo con error de la API', async () => {
    post.mockRejectedValue(new ApiError(422, 'VALIDATION_FAILED', 'x', { 'tenant.name': ['Nombre no válido'] }))
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText('Nombre no válido')).toBeInTheDocument()
    expect(screen.getByLabelText(es.signup.tenantName)).toBeVisible()
  })

  it('sin la comprobación de seguridad resuelta no envía', async () => {
    fakeTurnstile.autoSolve = false
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText(es.captcha.required)).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
  })

  it('un token rechazado se muestra junto al widget y el reintento lleva un token nuevo', async () => {
    const expired = 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.'
    post
      .mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'x', { captcha_token: [expired] }))
      .mockResolvedValueOnce({ data: { data: { message: 'ok' } } })
    // El widget nuevo tarda en dar su token: mientras, el aviso sigue a la vista y con role="alert".
    fakeTurnstile.holdFrom = 2
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByRole('alert')).toHaveTextContent(expired)
    expect(fakeTurnstile.mounts).toBe(2)

    act(() => fakeTurnstile.solve())
    expect(screen.queryByText(expired)).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: es.signup.submit }))
    expect(post).toHaveBeenLastCalledWith('/public/signup', expect.objectContaining({ captcha_token: 'captcha-ok-2' }))
  })

  it('tras cualquier otro error también pide un token nuevo (503 de Cloudflare)', async () => {
    const unavailable = 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.'
    post.mockRejectedValue(new ApiError(503, 'CAPTCHA_UNAVAILABLE', unavailable))
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText(unavailable)).toBeInTheDocument()
    expect(fakeTurnstile.mounts).toBe(2)
  })

  it('muestra un aviso amable si el alta está limitada (429)', async () => {
    post.mockRejectedValue(new ApiError(429, 'TOO_MANY_REQUESTS', 'Too Many Attempts.'))
    renderWizard()
    await screen.findByTestId('plan-total')

    await fillAll()

    expect(await screen.findByText(es.signup.tooManyRequests)).toBeInTheDocument()
  })

  it('si los precios fallan deja registrarse igualmente', async () => {
    get.mockRejectedValue(
      new ApiError(503, 'HTTP_ERROR', 'Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.')
    )
    renderWizard()

    expect(
      await screen.findByText('Los precios no están disponibles en este momento. Inténtalo de nuevo más tarde.')
    ).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.signup.next })).toBeEnabled()
  })
})
