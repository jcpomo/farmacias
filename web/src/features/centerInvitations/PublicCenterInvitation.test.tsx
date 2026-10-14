import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'

import { es } from '@/i18n/es'
import { ApiError } from '@/lib/api/errors'
import type { PublicCenterInvitation as Invitation } from '@/lib/api/types'
import { makeCenterOptions } from '@/test/fixtures'
import { fakeTurnstile } from '@/test/turnstile'

import { PublicCenterInvitation } from './PublicCenterInvitation'

const get = vi.fn()
const post = vi.fn()

vi.mock('@/lib/api/client', () => ({
  publicApi: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
}))

// Los pasos y esquemas reales los prueba 4B: aquí cada paso es un único campo obligatorio `campo_N`, y el paso 7
// en modo público añade la casilla de consentimiento del formulario, como `Step7Fields`.
vi.mock('@/features/centers/steps/CenterStepFields', async () => {
  const { useFormContext } = await import('react-hook-form')

  return {
    CenterStepFields: function StepStub({ step, mode }: { step: number; mode: string }) {
      const { register, formState } = useFormContext<Record<string, unknown>>()
      const message = formState.errors[`campo_${step}`]?.message
      const consentMessage = formState.errors.consentimiento?.message

      return (
        <div>
          <label>
            {`Campo ${step} (${mode})`}
            <input key={step} aria-invalid={message ? true : undefined} {...register(`campo_${step}`)} />
          </label>
          {message ? <p>{String(message)}</p> : null}
          {step === 7 && mode === 'public' ? (
            <>
              <label>
                <input type="checkbox" {...register('consentimiento')} />
                Consentimiento
              </label>
              {consentMessage ? <p>{String(consentMessage)}</p> : null}
            </>
          ) : null}
        </div>
      )
    },
  }
})

vi.mock('@/features/centers/schemas', () => {
  type Values = Record<string, unknown>
  type Issue = { path: string; message: string }
  type SetError = (path: string, error: { type: string; message: string }) => void

  const stepIssues = (step: number, values: Values, ctx: { mode: string }): Issue[] => {
    if (ctx.mode !== 'public') throw new Error(`modo inesperado: ${ctx.mode}`)
    const issues: Issue[] = values[`campo_${step}`] ? [] : [{ path: `campo_${step}`, message: 'Campo obligatorio' }]
    if (step === 7 && values.consentimiento !== true)
      issues.push({ path: 'consentimiento', message: 'Acepta la política' })

    return issues
  }

  return {
    stepIssues,
    firstInvalidStep: (values: Values, ctx: { mode: string }) =>
      [1, 2, 3, 4, 5, 6, 7].find(step => stepIssues(step, values, ctx).length > 0) ?? null,
    showIssues: (issues: Issue[], setError: SetError) => {
      for (const issue of issues) setError(issue.path, { type: 'validate', message: issue.message })
    },
    // Como el real en modo público: sin `status` ni `pharmacy_ids`, con el consentimiento del formulario.
    toCenterPayload: (values: Values, mode: string) => {
      if (mode !== 'public') throw new Error(`modo inesperado: ${mode}`)

      return {
        ...Object.fromEntries(Object.entries(values).filter(([key]) => key.startsWith('campo_'))),
        consentimiento: values.consentimiento,
      }
    },
  }
})

vi.mock('@/features/centers/schemas/errors', () => ({
  applyCenterErrors: (
    error: { fieldErrors: Record<string, string[]> },
    setError: (path: string, error: { type: string; message: string }) => void
  ) => {
    let first: number | null = null

    for (const [key, messages] of Object.entries(error.fieldErrors)) {
      const step = key === 'consentimiento' ? 7 : key.startsWith('campo_') ? Number(key.replace('campo_', '')) : null
      if (step === null) continue
      setError(key, { type: 'server', message: messages[0] ?? '' })
      if (first === null || step < first) first = step
    }

    return first
  },
}))

const t = es.centerInvitations.public
const c = es.centers
const TOKEN = 'a'.repeat(64)
const URL = `/public/center-invitations/${TOKEN}`
const invitation: Invitation = {
  tenant_name: 'Farmacias Ruzafa',
  pharmacies: [{ name: 'Farmacia Centro', city: 'Valencia' }],
  expires_at: '2026-10-23T10:00:00+00:00',
  options: makeCenterOptions(),
}

function renderPage(token = TOKEN) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <PublicCenterInvitation token={token} />
    </QueryClientProvider>
  )
}

async function fillUntilLastStep() {
  for (let n = 1; n <= 7; n++) {
    await userEvent.type(await screen.findByLabelText(`Campo ${n} (public)`), `valor ${n}`)
    if (n < 7) await userEvent.click(screen.getByRole('button', { name: c.next }))
  }
}

describe('PublicCenterInvitation', () => {
  beforeEach(() => {
    get.mockReset().mockResolvedValue({ data: { data: invitation } })
    post.mockReset()
  })

  it('muestra el cliente, las farmacias, la caducidad y el primer paso en modo público', async () => {
    renderPage()

    expect(await screen.findByText(t.intro('Farmacias Ruzafa'))).toBeInTheDocument()
    expect(screen.getByText('Farmacia Centro (Valencia)')).toBeInTheDocument()
    expect(screen.getByText(t.expiresAt('23/10/2026'))).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: es.centers.stepTitles[0] })).toBeInTheDocument()
    expect(screen.getByLabelText('Campo 1 (public)')).toBeInTheDocument()
    expect(get).toHaveBeenCalledWith(URL)
  })

  it('no avanza si el paso no es válido y «Atrás» conserva lo escrito', async () => {
    renderPage()
    await screen.findByLabelText('Campo 1 (public)')

    await userEvent.click(screen.getByRole('button', { name: c.next }))
    expect(screen.getByText('Campo obligatorio')).toBeInTheDocument()
    expect(screen.queryByLabelText('Campo 2 (public)')).not.toBeInTheDocument()

    expect(screen.queryByRole('button', { name: c.back })).not.toBeInTheDocument()

    await userEvent.type(screen.getByLabelText('Campo 1 (public)'), 'Residencia')
    await userEvent.click(screen.getByRole('button', { name: c.next }))
    expect(screen.getByLabelText('Campo 2 (public)')).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: c.stepTitles[1] })).toHaveFocus()

    await userEvent.click(screen.getByRole('button', { name: c.back }))
    expect(screen.getByLabelText('Campo 1 (public)')).toHaveValue('Residencia')
  })

  it('exige el consentimiento del paso 7 y envía la ficha sin estado ni farmacias; después da las gracias', async () => {
    post.mockResolvedValue({ data: { data: { nombre_centro: 'Residencia Los Olivos' } } })
    renderPage()
    await fillUntilLastStep()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(screen.getByText('Acepta la política')).toBeInTheDocument()
    expect(post).not.toHaveBeenCalled()

    await userEvent.click(screen.getByLabelText('Consentimiento'))
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(post).toHaveBeenCalledWith(URL, {
      ...Object.fromEntries(Array.from({ length: 7 }, (_, i) => [`campo_${i + 1}`, `valor ${i + 1}`])),
      consentimiento: true,
      captcha_token: 'captcha-ok',
    })
    expect(await screen.findByText(t.doneBody('Residencia Los Olivos'))).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: t.submit })).not.toBeInTheDocument()
  })

  it('un 422 lleva al primer paso con error y lo pinta', async () => {
    post.mockRejectedValue(
      new ApiError(422, 'VALIDATION_FAILED', 'Los datos enviados no son válidos.', { campo_2: ['Revisa este campo.'] })
    )
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText('Revisa este campo.')).toBeInTheDocument()
    expect(screen.getByLabelText('Campo 2 (public)')).toBeInTheDocument()
    await waitFor(() => expect(screen.getByLabelText('Campo 2 (public)')).toHaveFocus())
  })

  it('sin la comprobación de seguridad resuelta no envía y lo dice junto al widget', async () => {
    fakeTurnstile.autoSolve = false
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(screen.getByRole('group', { name: es.captcha.label })).toHaveAccessibleDescription(es.captcha.required)
    expect(post).not.toHaveBeenCalled()
  })

  it('un token rechazado se muestra junto al widget y el reintento lleva uno nuevo', async () => {
    const expired = 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.'
    post
      .mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'x', { captcha_token: [expired] }))
      .mockResolvedValueOnce({ data: { data: { nombre_centro: 'Residencia Los Olivos' } } })
    fakeTurnstile.holdFrom = 2
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByRole('alert')).toHaveTextContent(expired)
    expect(fakeTurnstile.mounts).toBe(2)
    expect(screen.getByRole('heading', { name: c.stepTitles[6] })).toBeInTheDocument()

    // Un token nuevo borra el aviso del anterior.
    act(() => fakeTurnstile.solve())
    expect(screen.queryByText(expired)).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(post).toHaveBeenLastCalledWith(URL, expect.objectContaining({ captcha_token: 'captcha-ok-2' }))
    expect(await screen.findByText(t.doneBody('Residencia Los Olivos'))).toBeInTheDocument()
  })

  it('el aviso de la comprobación de seguridad desaparece al cambiar de paso', async () => {
    const expired = 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.'
    post.mockRejectedValueOnce(new ApiError(422, 'VALIDATION_FAILED', 'x', { captcha_token: [expired] }))
    fakeTurnstile.holdFrom = 2
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))
    await userEvent.click(screen.getByRole('button', { name: t.submit }))
    expect(await screen.findByRole('alert')).toHaveTextContent(expired)

    await userEvent.click(screen.getByRole('button', { name: c.back }))

    expect(screen.queryByText(expired)).not.toBeInTheDocument()
  })

  it('Cloudflare sin respuesta (503) avisa con el mensaje de la API y pide otro token', async () => {
    const unavailable = 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.'
    post.mockRejectedValue(new ApiError(503, 'CAPTCHA_UNAVAILABLE', unavailable))
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(unavailable)).toBeInTheDocument()
    expect(fakeTurnstile.mounts).toBe(2)
  })

  it('un 429 al enviar avisa de demasiadas peticiones y se puede reintentar', async () => {
    post.mockRejectedValue(new ApiError(429, 'TOO_MANY_REQUESTS', 'Throttled'))
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(t.tooMany)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: t.submit })).toBeEnabled()
  })

  it('deshabilita el envío mientras la petición está en curso', async () => {
    let resolve: (value: unknown) => void = () => {}
    post.mockReturnValue(new Promise(r => (resolve = r)))
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(screen.getByRole('button', { name: t.submit })).toBeDisabled()
    expect(post).toHaveBeenCalledTimes(1)

    resolve({ data: { data: { nombre_centro: 'Residencia Los Olivos' } } })
    expect(await screen.findByText(t.doneTitle)).toBeInTheDocument()
  })

  it('las pantallas finales ponen el foco en su título (h1)', async () => {
    post.mockResolvedValue({ data: { data: { nombre_centro: 'Residencia Los Olivos' } } })
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))
    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    await waitFor(() => expect(screen.getByRole('heading', { level: 1, name: t.doneTitle })).toHaveFocus())
  })

  it('si la invitación caduca mientras se rellena (410 al enviar), muestra el aviso de caducada', async () => {
    post.mockRejectedValue(new ApiError(410, 'INVITATION_EXPIRED', 'Esta invitación ya no es válida.'))
    renderPage()
    await fillUntilLastStep()
    await userEvent.click(screen.getByLabelText('Consentimiento'))

    await userEvent.click(screen.getByRole('button', { name: t.submit }))

    expect(await screen.findByText(t.expiredTitle)).toBeInTheDocument()
  })

  it('un enlace inexistente o anulado (404) muestra su aviso', async () => {
    get.mockRejectedValue(new ApiError(404, 'NOT_FOUND', 'Esta invitación no existe o se ha anulado.'))
    renderPage()

    expect(await screen.findByText(t.notFoundTitle)).toBeInTheDocument()
    expect(screen.getByText(t.notFoundBody)).toBeInTheDocument()
    expect(screen.getByRole('heading', { level: 1, name: t.notFoundTitle })).toHaveFocus()
  })

  it('una invitación caducada o usada (410) muestra su aviso', async () => {
    get.mockRejectedValue(new ApiError(410, 'INVITATION_EXPIRED', 'Esta invitación ya no es válida.'))
    renderPage()

    expect(await screen.findByText(t.expiredTitle)).toBeInTheDocument()
    expect(screen.getByText(t.expiredBody)).toBeInTheDocument()
    expect(screen.getByRole('heading', { level: 1, name: t.expiredTitle })).toHaveFocus()
  })

  it('un token sin formato válido no llama a la API', async () => {
    renderPage('corto')

    expect(await screen.findByText(t.notFoundTitle)).toBeInTheDocument()
    expect(get).not.toHaveBeenCalled()
  })

  it('otros errores se pueden reintentar', async () => {
    get.mockRejectedValue(new ApiError(0, 'NETWORK_ERROR', es.errors.network))
    renderPage()

    expect(await screen.findByText(es.errors.network)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: es.common.retry })).toBeInTheDocument()
  })
})
