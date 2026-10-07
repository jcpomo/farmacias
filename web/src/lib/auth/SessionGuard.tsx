'use client'

import { signOut, useSession } from 'next-auth/react'
import { useEffect } from 'react'

import { handleUnauthorized } from '@/lib/api/unauthorized'

/**
 * Si /auth/me revoca la sesión (401 o 403 suspendida/desactivada), NextAuth sigue devolviendo una sesión
 * autenticada pero sin `account`: se cierra una sola vez y se vuelve al login en lugar de pintar la app rota.
 */
export function SessionGuard() {
  const { data, status } = useSession()
  const revoked = status === 'authenticated' && !data?.account

  useEffect(() => {
    if (revoked) handleUnauthorized(() => signOut({ callbackUrl: '/login' }))
  }, [revoked])

  return null
}
