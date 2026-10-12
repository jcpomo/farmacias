import type { NextAuthOptions } from 'next-auth'
import CredentialsProvider from 'next-auth/providers/credentials'

import { API_URL } from '@/lib/api/client'
import type { SessionData } from '@/lib/api/types'

import { authCookies, secureCookies } from './cookies'
import { needsRefresh, REFRESH_INTERVAL_MS, refreshAccount, RETRY_AFTER_ERROR_MS } from './refreshAccount'

type LoginBody = { data: SessionData & { token: string } }

function errorCode(body: unknown): string {
  if (typeof body === 'object' && body !== null && 'code' in body && typeof body.code === 'string') return body.code

  return 'UNKNOWN'
}

const SECURE_COOKIES = secureCookies()

export const authOptions: NextAuthOptions = {
  session: { strategy: 'jwt', maxAge: 60 * 60 * 8 },
  useSecureCookies: SECURE_COOKIES,
  cookies: authCookies(SECURE_COOKIES),
  pages: { signIn: '/login' },
  providers: [
    CredentialsProvider({
      name: 'Gesfar',
      credentials: { email: { type: 'email' }, password: { type: 'password' } },
      async authorize(credentials) {
        let response: Response

        try {
          response = await fetch(`${API_URL}/auth/login`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ email: credentials?.email, password: credentials?.password, device_name: 'web' }),
          })
        } catch {
          throw new Error('NETWORK_ERROR')
        }

        const body: unknown = await response.json().catch(() => null)

        if (!response.ok) throw new Error(errorCode(body))

        const { token, ...account } = (body as LoginBody).data

        return {
          id: String(account.user.id),
          email: account.user.email,
          name: account.user.name,
          accessToken: token,
          account,
        }
      },
    }),
  ],
  callbacks: {
    async jwt({ token, user, trigger }) {
      if (user) {
        token.accessToken = user.accessToken
        token.account = user.account
        token.refreshedAt = Date.now()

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

      await fetch(`${API_URL}/auth/logout`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token.accessToken}`, Accept: 'application/json' },
      }).catch(() => undefined)
    },
  },
}
