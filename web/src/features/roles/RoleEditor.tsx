'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'
import { useState } from 'react'

import { LoadError } from '@/components/feedback/LoadError'

import { useRole } from './api'
import { RoleForm } from './RoleForm'

export function RoleEditor({ id }: { id: number }) {
  const [deleted, setDeleted] = useState(false)
  const { data: role, isPending, error, refetch } = useRole(id, !deleted)

  if (isPending) return <CircularProgress />
  if (error || !role) return <LoadError error={error} onRetry={refetch} />

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{role.name}</Typography>
      <RoleForm key={role.id} role={role} onDeleted={() => setDeleted(true)} />
    </Stack>
  )
}
