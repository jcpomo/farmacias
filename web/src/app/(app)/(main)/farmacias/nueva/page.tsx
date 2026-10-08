import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { PharmacyForm } from '@/features/pharmacies/PharmacyForm'
import { emptyPharmacy } from '@/features/pharmacies/schemas'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.pharmacies.new }

export default async function NewPharmacyPage() {
  await requireTenantPermission('pharmacies.create')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.pharmacies.new}</Typography>
      <PharmacyForm defaultValues={emptyPharmacy} />
    </Stack>
  )
}
