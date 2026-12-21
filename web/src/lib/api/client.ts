import axios, { type AxiosInstance } from 'axios'

import { toApiError } from './errors'
import { apiUrl } from './url'

type ClientOptions = { token?: string; onUnauthorized?: () => void; onSubscriptionRequired?: () => void }

export function createApiClient({ token, onUnauthorized, onSubscriptionRequired }: ClientOptions = {}): AxiosInstance {
  const instance = axios.create({ headers: { Accept: 'application/json' }, timeout: 20_000 })

  instance.interceptors.request.use(config => {
    // En cada petición: `publicApi` se crea al cargar el módulo, antes de que importe de dónde sale la URL.
    const baseURL = apiUrl()
    // Producción sin la configuración de la página (`MISSING_ENV`): falla a la vista en vez de ir a otro sitio.
    if (!baseURL) throw new Error('Falta la configuración de la web (URL de la API).')
    config.baseURL = baseURL
    if (token) config.headers.Authorization = `Bearer ${token}`

    return config
  })

  instance.interceptors.response.use(
    response => response,
    (error: unknown) => {
      const apiError = toApiError(error)

      if (apiError.status === 401 && token) onUnauthorized?.()
      if (apiError.status === 402 && apiError.code === 'SUBSCRIPTION_REQUIRED' && token) onSubscriptionRequired?.()

      return Promise.reject(apiError)
    }
  )

  return instance
}

export const publicApi = createApiClient()
