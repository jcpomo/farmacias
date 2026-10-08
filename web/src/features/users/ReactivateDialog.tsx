'use client'

import {
  Alert,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  Stack,
} from '@mui/material'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'

import { useUserAction } from './api'
import type { InactiveUser } from './inactive'

const t = es.users

export function ReactivateDialog({ user, onClose }: { user: InactiveUser | null; onClose: () => void }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const action = useUserAction()
  const [error, setError] = useState<ApiError | null>(null)

  const close = () => {
    setError(null)
    onClose()
  }

  const reactivate = async () => {
    if (!user) return
    setError(null)

    try {
      await action.mutateAsync({ id: user.userId, action: 'activate' })
      enqueueSnackbar(t.reactivated(user.name), { variant: 'success' })
      router.push(`/usuarios/${user.userId}`)
    } catch (e) {
      setError(toApiError(e))
    }
  }

  return (
    <Dialog open={user !== null} onClose={action.isPending ? undefined : close} maxWidth="xs" fullWidth>
      <DialogTitle>{t.reactivateTitle}</DialogTitle>
      <DialogContent>
        <Stack spacing={2}>
          <DialogContentText>{user ? t.reactivateBody(user.name) : ''}</DialogContentText>
          {error &&
            (error.code === 'PLAN_LIMIT_REACHED' ? (
              <PlanLimitNotice message={error.message} />
            ) : (
              <Alert severity="error">{error.message}</Alert>
            ))}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button onClick={close} disabled={action.isPending}>
          {es.common.cancel}
        </Button>
        <Button variant="contained" onClick={() => void reactivate()} disabled={action.isPending}>
          {t.reactivate}
        </Button>
      </DialogActions>
    </Dialog>
  )
}
