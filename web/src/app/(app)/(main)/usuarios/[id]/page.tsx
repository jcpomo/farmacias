import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { UserDetail } from '@/features/users/UserDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.users.detailTitle }

export default async function UserPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('users.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <UserDetail id={id} />
}
