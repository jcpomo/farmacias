'use client'

import { useSession } from 'next-auth/react'
import { usePathname, useRouter } from 'next/navigation'
import { useEffect } from 'react'

import { isPublicPath } from './publicPaths'
import { needsTwoFactorSetup, TWO_FACTOR_SETUP_PATH } from './twoFactor'

/**
 * Los layouts de servidor solo miran la sesión al navegar: si el refresco de la cuenta (callback `jwt`) trae ahora la
 * verificación en dos pasos obligatoria sin configurar (p. ej., el Titular la acaba de exigir), se lleva al usuario a
 * `/configurar-verificacion` sin esperar a la siguiente navegación. No actúa en las páginas públicas ni en la propia
 * página de configuración.
 */
export function TwoFactorSetupGuard() {
  const { data, status } = useSession()
  const pathname = usePathname()
  const router = useRouter()
  const account = status === 'authenticated' ? data?.account : undefined
  const pending = account !== undefined && needsTwoFactorSetup(account)
  const exempt = isPublicPath(pathname) || pathname === TWO_FACTOR_SETUP_PATH

  useEffect(() => {
    if (pending && !exempt) router.replace(TWO_FACTOR_SETUP_PATH)
  }, [pending, exempt, router])

  return null
}
