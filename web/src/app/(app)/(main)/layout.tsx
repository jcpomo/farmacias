import type { ReactNode } from 'react'

import { BlockedScreen } from '@/features/billing/BlockedScreen'
import { requireTenantSession } from '@/lib/auth/session'

export default async function MainLayout({ children }: { children: ReactNode }) {
  const { account } = await requireTenantSession()

  if (account.billing?.status === 'expired') {
    return (
      <BlockedScreen
        isOwner={account.permissions.includes('billing.manage')}
        purgeAt={account.billing.purge_scheduled_at}
      />
    )
  }

  return children
}
