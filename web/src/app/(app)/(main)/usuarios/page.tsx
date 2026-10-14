import type { Metadata } from 'next'

import type { UserFilters } from '@/features/users/api'
import { UsersTable } from '@/features/users/UsersTable'
import { es } from '@/i18n/es'
import { filtersFromSearchParams, type PageSearchParams } from '@/lib/api/urlFilters'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.users.title }

/** `?active=&pharmacy=` llegan del enlace «Usuarios activos» del panel (spec 6C §5.1). */
export default async function UsersPage({ searchParams }: { searchParams: Promise<PageSearchParams> }) {
  const { account } = await requireTenantPermission('users.view')
  const initialFilters = filtersFromSearchParams<UserFilters>(await searchParams, {
    active: ['true', 'false'],
    pharmacy: account.pharmacies.map(pharmacy => String(pharmacy.id)),
  })

  return <UsersTable key={JSON.stringify(initialFilters)} initialFilters={initialFilters} />
}
