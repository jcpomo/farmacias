import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { IncidentEditView } from '@/features/incidents/IncidentEditView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.incidents.edit }

/** Sin exigir `incidents.update`: quien creó la incidencia también la edita (spec §3.4); decide `abilities.update`. */
export default async function EditIncidentPage({ params }: { params: Promise<{ id: string }> }) {
  await requireTenantPermission('incidents.view')
  const id = parseId((await params).id)

  if (id === null) notFound()

  return <IncidentEditView id={id} />
}
