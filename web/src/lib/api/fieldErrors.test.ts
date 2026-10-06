import { ApiError } from './errors'
import { applyFieldErrors } from './fieldErrors'

type Form = { owner: { email: string }; tenant: { name: string } }

describe('applyFieldErrors', () => {
  it('pinta los errores de claves anidadas en su campo', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'x', { 'owner.email': ['Ya existe.', 'Otro'] })

    const applied = applyFieldErrors<Form>(error, setError, ['owner.email', 'tenant.name'])

    expect(applied).toBe(true)
    expect(setError).toHaveBeenCalledWith('owner.email', { type: 'server', message: 'Ya existe.' })
  })

  it('ignora claves que no son campos del formulario', () => {
    const setError = vi.fn()
    const error = new ApiError(422, 'VALIDATION_FAILED', 'x', { demo_request_id: ['No válido'] })

    expect(applyFieldErrors<Form>(error, setError, ['owner.email'])).toBe(false)
    expect(setError).not.toHaveBeenCalled()
  })
})
