import { AxiosError, AxiosHeaders, CanceledError, type InternalAxiosRequestConfig } from 'axios'

import { es } from '@/i18n/es'

import { ApiError, toApiError } from './errors'

function axiosErrorWith(status: number, data: unknown): AxiosError {
  const config = { headers: new AxiosHeaders() } as InternalAxiosRequestConfig

  return new AxiosError('fail', 'ERR_BAD_REQUEST', config, {}, { status, statusText: '', data, headers: {}, config })
}

describe('toApiError', () => {
  it('lee message, code y errors del formato de la API', () => {
    const error = toApiError(
      axiosErrorWith(422, {
        message: 'Los datos enviados no son válidos.',
        code: 'VALIDATION_FAILED',
        errors: { 'owner.email': ['Ya existe.'] },
      })
    )

    expect(error).toBeInstanceOf(ApiError)
    expect(error.status).toBe(422)
    expect(error.code).toBe('VALIDATION_FAILED')
    expect(error.message).toBe('Los datos enviados no son válidos.')
    expect(error.fieldErrors).toEqual({ 'owner.email': ['Ya existe.'] })
  })

  it('convierte un fallo de red en NETWORK_ERROR', () => {
    const error = toApiError(new AxiosError('Network Error', 'ERR_NETWORK'))

    expect(error.status).toBe(0)
    expect(error.code).toBe('NETWORK_ERROR')
    expect(error.message).toBe(es.errors.network)
  })

  it('usa valores genéricos si la respuesta no tiene el formato esperado', () => {
    const error = toApiError(axiosErrorWith(502, '<html>Bad gateway</html>'))

    expect(error.code).toBe('HTTP_ERROR')
    expect(error.message).toBe(es.errors.generic)
    expect(error.fieldErrors).toEqual({})
  })

  it('devuelve la misma instancia si ya es ApiError', () => {
    const original = new ApiError(403, 'FORBIDDEN', 'No')

    expect(toApiError(original)).toBe(original)
  })

  it('conserva en details los errores que no son de campo (USER_EXISTS_INACTIVE)', () => {
    const error = toApiError(
      axiosErrorWith(409, {
        message: 'Ya existe un usuario desactivado con ese email.',
        code: 'USER_EXISTS_INACTIVE',
        errors: { user_id: 5, name: 'Ana López' },
      })
    )

    expect(error.fieldErrors).toEqual({})
    expect(error.details).toEqual({ user_id: 5, name: 'Ana López' })
  })

  it('distingue una petición cancelada (ERR_CANCELED) de un fallo de red', () => {
    const error = toApiError(new CanceledError())

    expect(error).toMatchObject({ status: 0, code: 'CANCELED', message: es.errors.canceled })
  })
})
