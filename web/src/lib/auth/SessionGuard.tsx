'use client'

import { signOut, useSession } from 'next-auth/react'
import { usePathname } from 'next/navigation'
import { useEffect } from 'react'

import { handleUnauthorized } from '@/lib/api/unauthorized'

import { isPublicPath } from './publicPaths'

/**
 * Si /auth/me revoca la sesión (401 o 403 suspendida/desactivada), NextAuth sigue devolviendo una sesión
 * autenticada pero sin `account`: se cierra una sola vez y se vuelve al login en lugar de pintar la app rota. En las
 * páginas públicas (alta, invitación de centros, textos legales) no se expulsa a nadie: no usan la sesión.
 */
export function SessionGuard() {
  const { data, status } = useSession()
  const pathname = usePathname()
  const revoked = status === 'authenticated' && !data?.account
  const publicPage = isPublicPath(pathname)

  useEffect(() => {
    if (revoked && !publicPage) handleUnauthorized(() => signOut({ callbackUrl: '/login' }))
  }, [revoked, publicPage])

  return null
}
