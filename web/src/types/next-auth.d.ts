import type { SessionData } from '@/lib/api/types'

declare module 'next-auth' {
  interface Session {
    /** Ausentes cuando la sesión se ha revocado (401 o 403 suspendida/desactivada en /auth/me). */
    accessToken?: string
    account?: SessionData
  }

  interface User {
    accessToken: string
    account: SessionData
  }
}

declare module 'next-auth/jwt' {
  interface JWT {
    accessToken?: string
    account?: SessionData
    refreshedAt?: number
  }
}
