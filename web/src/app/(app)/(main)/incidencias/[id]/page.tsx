import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { IncidentDetail } from '@/features/incidents/IncidentDetail'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.incidents.detailTitle }

export default async function IncidentPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('incidents.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <IncidentDetail id={id} />
}
