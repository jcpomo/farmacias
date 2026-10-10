import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { emptyShipmentForm } from '@/features/shipments/schemas/form'
import { ShipmentForm } from '@/features/shipments/ShipmentForm'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.shipments.new }

export default async function NewShipmentPage() {
  const { account } = await requireTenantPermission('shipments.create')
  const { pharmacies } = account
  // Con una sola farmacia visible ya viene elegida (spec §4).
  const defaultValues = emptyShipmentForm(pharmacies.length === 1 ? pharmacies[0].id : null)

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.shipments.new}</Typography>
      <ShipmentForm pharmacies={pharmacies} defaultValues={defaultValues} />
    </Stack>
  )
}
