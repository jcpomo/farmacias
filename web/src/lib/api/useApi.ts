'use client'

import type { AxiosInstance } from 'axios'
import { signOut, useSession } from 'next-auth/react'
import { useRouter } from 'next/navigation'
import { useMemo } from 'react'

import { createApiClient } from './client'
import { handleSubscriptionRequired, handleUnauthorized, loginCallbackUrl } from './unauthorized'

export function useApi(): AxiosInstance {
  const { data, update } = useSession()
  const router = useRouter()
  const token = data?.accessToken

  return useMemo(
    () =>
      createApiClient({
        token,
        onUnauthorized: () => {
          handleUnauthorized(() => signOut({ callbackUrl: loginCallbackUrl(window.location) }))
        },
        onSubscriptionRequired: () => {
          // La sesión tenía un estado de cobro antiguo: refrescarla hace que el layout muestre el bloqueo.
          void handleSubscriptionRequired(() => update().then(() => router.refresh()))
        },
      }),
    [token, update, router]
  )
}
