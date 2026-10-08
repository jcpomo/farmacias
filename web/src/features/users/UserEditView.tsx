'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'

import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useUser } from './api'
import { UserForm } from './UserForm'

export function UserEditView({ id }: { id: number }) {
  const { data: user, isPending, error, refetch } = useUser(id)

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.users.edit}</Typography>
      {isPending ? (
        <CircularProgress />
      ) : error || !user ? (
        <LoadError error={error} onRetry={refetch} />
      ) : (
        <UserForm key={user.id} user={user} />
      )}
    </Stack>
  )
}
