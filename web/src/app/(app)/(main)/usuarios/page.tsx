import type { Metadata } from 'next'

import { UsersTable } from '@/features/users/UsersTable'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.users.title }

export default async function UsersPage() {
  await requireTenantPermission('users.view')

  return <UsersTable />
}
