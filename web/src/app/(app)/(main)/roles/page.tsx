import type { Metadata } from 'next'

import { RolesTable } from '@/features/roles/RolesTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.roles.title }

export default async function RolesPage() {
  await requireTenantPermission('roles.manage')

  return <RolesTable />
}
