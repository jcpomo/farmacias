import type { NextAuthOptions, User } from 'next-auth'
import CredentialsProvider from 'next-auth/providers/credentials'

import type { SessionData } from '@/lib/api/types'
import { forwardedClientHeaders, type IncomingHeaders } from '@/lib/api/internalProxy'
import { apiUrl } from '@/lib/api/url'

import { authCookies, secureCookies } from './cookies'
import { needsRefresh, REFRESH_INTERVAL_MS, refreshAccount, RETRY_AFTER_ERROR_MS } from './refreshAccount'
import { CHALLENGE_PREFIX } from './twoFactor'

type SessionBody = { data: SessionData & { token: string } }
type ApiResult = { ok: boolean; status: number; body: unknown }

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null
}

function errorCode(body: unknown): string {
  return isRecord(body) && typeof body.code === 'string' ? body.code : 'UNKNOWN'
}

/** Cabeceras de la petición del navegador que recibe `authorize` (next-auth las da como objeto). */
function requestHeaders(req: unknown): IncomingHeaders | undefined {
  return isRecord(req) && isRecord(req.headers) ? (req.headers as IncomingHeaders) : undefined
}

/**
 * Llamada del servidor de Next a la API. Lleva la IP del navegador y el secreto compartido (`INTERNAL_PROXY_SECRET`):
 * sin ellos, los limitadores por IP del login y del segundo paso contarían a todos como la IP del contenedor `web`.
 */
async function postJson(path: string, payload: Record<string, unknown>, req: unknown): Promise<ApiResult> {
  let response: Response

  try {
    response = await fetch(`${apiUrl()}${path}`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        ...forwardedClientHeaders(requestHeaders(req)),
      },
      body: JSON.stringify(payload),
    })
  } catch {
    throw new Error('NETWORK_ERROR')
  }

  return { ok: response.ok, status: response.status, body: await response.json().catch(() => null) }
}

/** `{data: {two_factor: true, challenge}}`: la contraseña es correcta y falta el código (contrato 7A-1). */
function challengeOf(body: unknown): string | null {
  if (!isRecord(body) || !isRecord(body.data)) return null

  const { two_factor: twoFactor, challenge } = body.data

  return twoFactor === true && typeof challenge === 'string' ? challenge : null
}

function toUser(body: unknown): User {
  const { token, ...account } = (body as SessionBody).data

  return {
    id: String(account.user.id),
    email: account.user.email,
    name: account.user.name,
    accessToken: token,
    account,
  }
}

/**
 * Error de `POST /auth/two-factor` → código para `loginErrorMessage`. El 422 trae el campo que falló (`code` o
 * `recovery_code`); un 422 sobre `challenge` es un reto que ya no sirve, como el 401.
 */
export function twoFactorErrorCode({ status, body }: Pick<ApiResult, 'status' | 'body'>): string {
  const fields = isRecord(body) && isRecord(body.errors) ? body.errors : {}

  if (status === 422 && 'challenge' in fields) return 'TWO_FACTOR_CHALLENGE_EXPIRED'
  if (status === 422 && 'recovery_code' in fields) return 'INVALID_RECOVERY_CODE'
  if (status === 422) return 'INVALID_TWO_FACTOR_CODE'

  return errorCode(body)
}

/** `update({accessToken})`: al confirmar con el token de solo configuración la API lo sustituye por uno completo. */
function swappedToken(data: unknown): string | null {
  return isRecord(data) && typeof data.accessToken === 'string' && data.accessToken !== '' ? data.accessToken : null
}

const SECURE_COOKIES = secureCookies()

export const authOptions: NextAuthOptions = {
  session: { strategy: 'jwt', maxAge: 60 * 60 * 8 },
  useSecureCookies: SECURE_COOKIES,
  cookies: authCookies(SECURE_COOKIES),
  // Con `error` propio, next-auth no sirve /api/auth/error (página sin la CSP de la app).
  pages: { signIn: '/login', error: '/login' },
  providers: [
    CredentialsProvider({
      id: 'credentials',
      name: 'Gesfar',
      credentials: { email: { type: 'email' }, password: { type: 'password' } },
      async authorize(credentials, req) {
        const result = await postJson(
          '/auth/login',
          { email: credentials?.email, password: credentials?.password, device_name: 'web' },
          req
        )

        if (!result.ok) throw new Error(errorCode(result.body))

        // Con la verificación activada no hay sesión todavía: el formulario pide el código con el reto.
        const challenge = challengeOf(result.body)
        if (challenge) throw new Error(`${CHALLENGE_PREFIX}${challenge}`)

        return toUser(result.body)
      },
    }),
    CredentialsProvider({
      id: 'two-factor',
      name: 'Gesfar (verificación en dos pasos)',
      credentials: { challenge: { type: 'text' }, code: { type: 'text' }, recovery_code: { type: 'text' } },
      async authorize(credentials, req) {
        const payload = credentials?.recovery_code
          ? { challenge: credentials.challenge, recovery_code: credentials.recovery_code }
          : { challenge: credentials?.challenge, code: credentials?.code }
        const result = await postJson('/auth/two-factor', payload, req)

        if (!result.ok) {
          const code = twoFactorErrorCode(result)
          const message = isRecord(result.body) ? result.body.message : null

          // El 429 (bloqueo por intentos fallidos) trae su propio texto: el formulario lo muestra tal cual.
          throw new Error(code === 'TOO_MANY_REQUESTS' && typeof message === 'string' ? `${code}:${message}` : code)
        }

        return toUser(result.body)
      },
    }),
  ],
  callbacks: {
    async jwt({ token, user, trigger, session }) {
      if (user) {
        token.accessToken = user.accessToken
        token.account = user.account
        token.refreshedAt = Date.now()

        return token
      }

      const swapped = trigger === 'update' ? swappedToken(session) : null

      if (swapped) {
        const result = await refreshAccount(swapped)

        // Solo un token válido del mismo usuario: desde el navegador no se puede colar otra sesión.
        if (result.status === 'ok' && result.account.user.id === token.account?.user.id) {
          token.accessToken = swapped
          token.account = result.account
          token.refreshedAt = Date.now()
        }

        return token
      }

      if (token.accessToken && (trigger === 'update' || needsRefresh(token.refreshedAt, Date.now()))) {
        const result = await refreshAccount(token.accessToken)

        if (result.status === 'ok') {
          token.account = result.account
          token.refreshedAt = Date.now()
        } else if (result.status === 'revoked') {
          // 401 (token revocado o caducado) o 403 TENANT_SUSPENDED/USER_DISABLED: la sesión deja de ser válida.
          delete token.account
          delete token.accessToken
        } else {
          // Fallo transitorio (API caída, timeout): se conserva la cuenta y se reintenta en un minuto.
          token.refreshedAt = Date.now() - REFRESH_INTERVAL_MS + RETRY_AFTER_ERROR_MS
        }
      }

      return token
    },
    async session({ session, token }) {
      if (token.accessToken && token.account) {
        session.accessToken = token.accessToken
        session.account = token.account
      }

      return session
    },
  },
  events: {
    async signOut({ token }) {
      if (!token.accessToken) return

      await fetch(`${apiUrl()}/auth/logout`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token.accessToken}`, Accept: 'application/json' },
      }).catch(() => undefined)
    },
  },
}
