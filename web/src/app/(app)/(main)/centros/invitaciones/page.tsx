import type { Metadata } from 'next'

import { CenterInvitationsTable } from '@/features/centerInvitations/CenterInvitationsTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centerInvitations.title }

export default async function CenterInvitationsPage() {
  await requireTenantPermission('centers.create')

  return <CenterInvitationsTable />
}
