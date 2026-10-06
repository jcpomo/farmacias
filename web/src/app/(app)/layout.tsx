import type { ReactNode } from 'react'

import { AppShell } from '@/components/layout/AppShell'
import { requireTenantSession } from '@/lib/auth/session'

export default async function TenantLayout({ children }: { children: ReactNode }) {
  await requireTenantSession()

  return <AppShell variant="tenant">{children}</AppShell>
}
