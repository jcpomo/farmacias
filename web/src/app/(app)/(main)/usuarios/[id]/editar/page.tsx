import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { UserEditView } from '@/features/users/UserEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.users.edit }

export default async function EditUserPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('users.update')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <UserEditView id={id} />
}
