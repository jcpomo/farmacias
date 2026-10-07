import type { Metadata } from 'next'

import { NotOwnerNotice, SubscriptionView } from '@/features/billing/SubscriptionView'
import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.billing.title }

export default async function SubscriptionPage({ searchParams }: { searchParams: Promise<{ checkout?: string }> }) {
  const session = await requireTenantSession()
  const { checkout } = await searchParams

  if (!session.account.permissions.includes('billing.manage')) {
    return <NotOwnerNotice />
  }

  return <SubscriptionView checkoutResult={checkout === 'success' || checkout === 'cancel' ? checkout : null} />
}
