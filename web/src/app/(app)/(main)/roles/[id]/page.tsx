import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { RoleEditor } from '@/features/roles/RoleEditor'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.roles.title }

export default async function RolePage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('roles.manage')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <RoleEditor id={id} />
}
