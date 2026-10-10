import type { Metadata } from 'next'

import { NotificationsTable } from '@/features/notifications/NotificationsTable'
import { es } from '@/i18n/es'
import { requireTenantSession } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.notifications.title }

/** Sin permiso específico (spec §5): cada usuario ve solo sus avisos. No tiene entrada en el menú: se llega desde la campana. */
export default async function NotificationsPage() {
  await requireTenantSession()

  return <NotificationsTable />
}
