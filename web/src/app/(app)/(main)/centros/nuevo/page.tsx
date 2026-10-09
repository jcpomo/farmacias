import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { NewCenterView } from '@/features/centers/NewCenterView'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.centers.new }

export default async function NewCenterPage() {
  await requireTenantPermission('centers.create')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.centers.new}</Typography>
      <NewCenterView />
    </Stack>
  )
}
