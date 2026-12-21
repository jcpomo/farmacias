import type { Metadata } from 'next'
import { headers } from 'next/headers'
import { Inter } from 'next/font/google'
import type { ReactNode } from 'react'

import { RuntimeEnvScript } from '@/components/RuntimeEnvScript'
import { es } from '@/i18n/es'
import { getSession } from '@/lib/auth/session'

import { Providers } from './providers'

const inter = Inter({ subsets: ['latin'], variable: '--font-inter' })

export const metadata: Metadata = { title: { default: es.app.name, template: `%s · ${es.app.name}` } }

export default async function RootLayout({ children }: { children: ReactNode }) {
  const session = await getSession()
  // Nonce de la CSP (`proxy.ts`): sin él el navegador bloquearía el script de configuración.
  const nonce = (await headers()).get('x-nonce') ?? undefined

  return (
    <html lang="es" className={inter.variable} suppressHydrationWarning>
      <head>
        <RuntimeEnvScript nonce={nonce} />
      </head>
      <body>
        <Providers session={session}>{children}</Providers>
      </body>
    </html>
  )
}
