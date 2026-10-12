import type { CookieOption } from 'next-auth'

type AuthCookies = { sessionToken: CookieOption; callbackUrl: CookieOption; csrfToken: CookieOption }

/**
 * Cookies con https, con el mismo criterio que next-auth: `NEXTAUTH_URL` manda; sin ella, en Vercel se sirve con https.
 * Se pasa también como `useSecureCookies` para que nombres y opciones no se separen nunca.
 */
export function secureCookies(env: Partial<Record<'NEXTAUTH_URL' | 'VERCEL', string>> = process.env): boolean {
  if (env.NEXTAUTH_URL) return env.NEXTAUTH_URL.startsWith('https://')

  return Boolean(env.VERCEL)
}

/**
 * Cookies de next-auth con nombres propios (`gesfar.*`): las de serie (`next-auth.*`) no dependen del puerto, así que
 * otra app con next-auth en otro puerto de localhost pisaba la sesión (JWEDecryptionFailed). Mismas opciones y prefijos
 * que next-auth (`__Secure-`, `__Host-` en el CSRF, `secure` con https). Solo las del login con credenciales: pkce,
 * state y nonce son de OAuth.
 */
export function authCookies(secure: boolean): AuthCookies {
  const prefix = secure ? '__Secure-' : ''
  const options = { httpOnly: true, sameSite: 'lax', path: '/', secure }

  return {
    sessionToken: { name: `${prefix}gesfar.session-token`, options },
    callbackUrl: { name: `${prefix}gesfar.callback-url`, options },
    csrfToken: { name: `${secure ? '__Host-' : ''}gesfar.csrf-token`, options },
  }
}
