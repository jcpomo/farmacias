import type { SessionData } from '@/lib/api/types'

/** Página a la que llevan los layouts mientras la verificación obligatoria no está configurada. */
export const TWO_FACTOR_SETUP_PATH = '/configurar-verificacion'

/**
 * `authorize` de next-auth solo puede devolver un texto de error: el reto del login en dos pasos viaja como
 * `TWO_FACTOR_CHALLENGE:<reto>` y el formulario lo recupera con `challengeFromError`.
 */
export const CHALLENGE_PREFIX = 'TWO_FACTOR_CHALLENGE:'

const CHALLENGE_PATTERN = /^[A-Za-z0-9]+$/

/**
 * La sesión tiene el token de solo configuración. `?.`: una cookie anterior al hito 7 no trae `two_factor` hasta que
 * el callback `jwt` la refresca (5 min).
 */
export function needsTwoFactorSetup(account: Pick<SessionData, 'two_factor'>): boolean {
  return account.two_factor?.required === true && account.two_factor.enabled !== true
}

export function homePath(account: Pick<SessionData, 'user'>): string {
  return account.user.is_superadmin ? '/platform' : '/'
}

export function challengeFromError(error: string | null | undefined): string | null {
  if (!error?.startsWith(CHALLENGE_PREFIX)) return null

  const challenge = error.slice(CHALLENGE_PREFIX.length)

  return CHALLENGE_PATTERN.test(challenge) ? challenge : null
}
