import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { RoleForm } from '@/features/roles/RoleForm'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.roles.new }

export default async function NewRolePage() {
  await requireTenantPermission('roles.manage')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.roles.new}</Typography>
      <RoleForm />
    </Stack>
  )
}
