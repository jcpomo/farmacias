import type { ReactNode } from 'react'

import { AppShell } from '@/components/layout/AppShell'
import { requirePlatformSession } from '@/lib/auth/session'

export default async function PlatformLayout({ children }: { children: ReactNode }) {
  await requirePlatformSession()

  return <AppShell variant="platform">{children}</AppShell>
}
