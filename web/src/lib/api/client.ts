import axios, { type AxiosInstance } from 'axios'

import { toApiError } from './errors'
import { apiUrl } from './url'

type ClientOptions = { token?: string; onUnauthorized?: () => void; onSubscriptionRequired?: () => void }

export function createApiClient({ token, onUnauthorized, onSubscriptionRequired }: ClientOptions = {}): AxiosInstance {
  const instance = axios.create({ headers: { Accept: 'application/json' }, timeout: 20_000 })

  instance.interceptors.request.use(config => {
    // En cada petición: `publicApi` se crea al cargar el módulo, antes de que importe de dónde sale la URL.
    config.baseURL = apiUrl()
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
