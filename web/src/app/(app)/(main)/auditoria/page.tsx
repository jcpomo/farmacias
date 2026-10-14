import type { Metadata } from 'next'

import { AuditTable } from '@/features/audit/AuditTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.audit.title }

/** Spec 6C §5.2: solo con `audit.view` (404 sin él, como la API). */
export default async function AuditPage() {
  await requireTenantPermission('audit.view')

  return <AuditTable />
}
