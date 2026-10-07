import axios, { type AxiosInstance } from 'axios'

import { toApiError } from './errors'

export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? 'http://localhost:8000/api'

type ClientOptions = { token?: string; onUnauthorized?: () => void; onSubscriptionRequired?: () => void }

export function createApiClient({ token, onUnauthorized, onSubscriptionRequired }: ClientOptions = {}): AxiosInstance {
  const instance = axios.create({ baseURL: API_URL, headers: { Accept: 'application/json' }, timeout: 20_000 })

  instance.interceptors.request.use(config => {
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
