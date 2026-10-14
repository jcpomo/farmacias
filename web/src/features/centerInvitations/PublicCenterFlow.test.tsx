import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { PublicCenterInvitation as Invitation } from '@/lib/api/types'
import type { centerToForm } from '@/features/centers/schemas/form'
import { makeCenter, makeCenterOptions } from '@/test/fixtures'

import { PublicCenterInvitation } from './PublicCenterInvitation'

const get = vi.fn()
const post = vi.fn()

vi.mock('@/lib/api/client', () => ({
  publicApi: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
}))

// Solo se siembra el formulario (pasos 1 a 6 válidos); pasos, esquemas y errores son los reales.
vi.mock('@/features/centers/schemas/form', async importOriginal => {
  const actual = await importOriginal<Record<string, unknown>>()

  return {
    ...actual,
    emptyCenterForm: () => ({ ...(actual.centerToForm as typeof centerToForm)(makeCenter()), consentimiento: false }),
  }
})

const t = es.centerInvitations.public
const c = es.centers
const TOKEN = 'a'.repeat(64)
const invitation: Invitation = {
  tenant_name: 'Farmacias Ruzafa',
  pharmacies: [{ name: 'Farmacia Centro', city: 'Valencia' }],
  expires_at: '2026-10-23T10:00:00+00:00',
  options: makeCenterOptions(),
}

async function goToLastStep() {
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <PublicCenterInvitation token={TOKEN} />
    </QueryClientProvider>
  )

  for (let step = 1; step < 7; step++) {
    await screen.findByRole('heading', { name: c.stepTitles[step - 1] })
    await userEvent.click(screen.getByRole('button', { name: c.next }))
  }

  await screen.findByRole('heading', { name: c.stepTitles[6] })
}

describe('flujo público con pasos y esquemas reales', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: invitation } })
    post.mockReset()
  })

  it('sin consentimiento no envía y enfoca la casilla; con él envía sin status ni pharmacy_ids', async () => {
    post.mockResolvedValue({ data: { data: { nombre_centro: 'Residencia Sol' } } })
    await goToLastStep()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(c.validation.consentRequired)).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.getByRole('checkbox', { name: /^Estoy de acuerdo/ })).toHaveFocus())

    await userEvent.click(screen.getByRole('checkbox', { name: /^Estoy de acuerdo/ }))
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(t.doneBody('Residencia Sol'))).toBeInTheDocument()
    const body = post.mock.calls[0]?.[1] as Record<string, unknown>
    expect(post.mock.calls[0]?.[0]).toBe(`/public/center-invitations/${TOKEN}`)
    expect(body.consentimiento).toBe(true)
    expect(body.captcha_token).toBe('captcha-ok')
    expect(body).not.toHaveProperty('status')
    expect(body).not.toHaveProperty('pharmacy_ids')
  })

  it('un 422 sobre consentimiento deja en el paso 7 con el mensaje', async () => {
    post.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Datos no válidos.', { consentimiento: ['Debes aceptar.'] })
    )
    await goToLastStep()
    await userEvent.click(screen.getByRole('checkbox', { name: /^Estoy de acuerdo/ }))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText('Debes aceptar.')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: c.stepTitles[6] })).toBeInTheDocument()
  })
})
