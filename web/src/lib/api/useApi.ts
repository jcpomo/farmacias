'use client'

import type { AxiosInstance } from 'axios'
import { signOut, useSession } from 'next-auth/react'
import { useMemo } from 'react'

import { createApiClient } from './client'
import { handleUnauthorized, loginCallbackUrl } from './unauthorized'

export function useApi(): AxiosInstance {
  const { data } = useSession()
  const token = data?.accessToken

  return useMemo(
    () =>
      createApiClient({
        token,
        onUnauthorized: () => {
          handleUnauthorized(() => signOut({ callbackUrl: loginCallbackUrl(window.location) }))
        },
      }),
    [token]
  )
}
