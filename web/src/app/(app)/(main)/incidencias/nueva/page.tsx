import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'
import { notFound } from 'next/navigation'

import { NewIncidentView } from '@/features/incidents/NewIncidentView'
import { es } from '@/i18n/es'
import { hasAny } from '@/lib/auth/permissions'
import { requireTenantPermission } from '@/lib/auth/session'
import { parseId } from '@/lib/routeParams'

export const metadata: Metadata = { title: es.incidents.new }

export default async function NewIncidentPage({
  searchParams,
}: {
  searchParams: Promise<{ center_id?: string | string[] }>
}) {
  const { account } = await requireTenantPermission('incidents.create')

  // El centro sale de `GET /centers`, que exige `centers.view`: sin él no hay alta posible (404, como sin permiso).
  if (!hasAny(account.permissions, 'centers.view')) notFound()

  const raw = (await searchParams).center_id
  // `?center_id=` llega desde la pestaña «Incidencias» de la ficha del centro (spec §6.2).
  const centerId = typeof raw === 'string' ? parseId(raw) : null

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.incidents.new}</Typography>
      <NewIncidentView initialCenterId={centerId} />
    </Stack>
  )
}
