import { Stack, Typography } from '@mui/material'
import type { Metadata } from 'next'

import { UserForm } from '@/features/users/UserForm'
import { es } from '@/i18n/es'
import { requireTenantPermission } from '@/lib/auth/session'

export const metadata: Metadata = { title: es.users.new }

export default async function NewUserPage() {
  await requireTenantPermission('users.create')

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.users.new}</Typography>
      <UserForm />
    </Stack>
  )
}
