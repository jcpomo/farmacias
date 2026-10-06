import type { Metadata } from 'next'
import { Inter } from 'next/font/google'
import type { ReactNode } from 'react'

import { es } from '@/i18n/es'
import { getSession } from '@/lib/auth/session'

import { Providers } from './providers'

const inter = Inter({ subsets: ['latin'], variable: '--font-inter' })

export const metadata: Metadata = { title: { default: es.app.name, template: `%s · ${es.app.name}` } }

export default async function RootLayout({ children }: { children: ReactNode }) {
  const session = await getSession()

  return (
    <html lang="es" className={inter.variable} suppressHydrationWarning>
      <body>
        <Providers session={session}>{children}</Providers>
      </body>
    </html>
  )
}
