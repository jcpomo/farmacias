'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import {
  Alert,
  Avatar,
  Button,
  Card,
  CardContent,
  Chip,
  CircularProgress,
  Grid,
  Stack,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DetailItem } from '@/components/data/DetailItem'
import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { FileList } from '@/features/files/FileList'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { OWNER_ROLE } from '@/lib/auth/roles'
import { usePermissions } from '@/lib/auth/usePermissions'
import { formatDateTime, fullName } from '@/lib/format'

import { useDeleteUser, useResetTwoFactor, useUser, useUserAction, type UserAction } from './api'

const t = es.users

type Confirming = 'deactivate' | 'delete' | 'resetTwoFactor' | null

export function UserDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const [deleted, setDeleted] = useState(false)
  const { data: user, isPending, error, refetch } = useUser(id, !deleted)
  const action = useUserAction()
  const remove = useDeleteUser(id)
  const resetTwoFactor = useResetTwoFactor(id)
  const [confirming, setConfirming] = useState<Confirming>(null)
  const [limitReached, setLimitReached] = useState(false)
  const [inUse, setInUse] = useState<string | null>(null)

  if (isPending) return <CircularProgress />
  if (error || !user) return <LoadError error={error} onRetry={refetch} />

  const isSelf = session?.account?.user.id === user.id
  const canUpdate = can('users.update')
  // Solo un Titular restablece la verificación de otro (contrato 7A-1); la propia se gestiona desde el perfil.
  const canResetTwoFactor = !!session?.account?.roles.includes(OWNER_ROLE) && !isSelf && user.two_factor_enabled
  const name = fullName(user)

  const run = async (kind: UserAction) => {
    setLimitReached(false)
    setInUse(null)

    try {
      await action.mutateAsync({ id, action: kind })
      enqueueSnackbar(t.done[kind], { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)

      if (apiError.code === 'PLAN_LIMIT_REACHED') setLimitReached(true)
      else if (kind === 'resend-invite' && apiError.status === 429)
        enqueueSnackbar(t.resendThrottled, { variant: 'error' })
      else if (apiError.code === 'RESOURCE_IN_USE') setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
      setConfirming(null)
    }
  }

  const onDelete = async () => {
    try {
      setInUse(null)
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/usuarios')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)

      // 409 RESOURCE_IN_USE: es el conductor de albaranes pendientes o en ruta.
      if (apiError.code === 'RESOURCE_IN_USE') setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
      setConfirming(null)
    }
  }

  const onResetTwoFactor = async () => {
    try {
      await resetTwoFactor.mutateAsync()
      enqueueSnackbar(t.twoFactorReset, { variant: 'success' })
    } catch (e) {
      // 403 con el motivo (techo de privilegios) o 422 si ya no la tenía activada: el mensaje de la API.
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      setConfirming(null)
    }
  }

  const address = [user.address, user.zip_code, user.city, user.province].filter(Boolean).join(', ')
  const details: [string, string][] = [
    [t.fields.email, user.email],
    [t.fields.dni, user.dni ?? es.common.empty],
    [t.fields.phone, user.phone ?? es.common.empty],
    [t.fields.address, address || es.common.empty],
    [t.lastLogin, user.last_login_at ? formatDateTime(user.last_login_at) : t.neverLoggedIn],
    [es.common.createdAt, formatDateTime(user.created_at)],
  ]

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'center' }}
        spacing={2}
      >
        <Stack direction="row" spacing={2} alignItems="center">
          <Avatar src={user.avatar_url ?? undefined} alt={name} sx={{ width: 56, height: 56 }}>
            {user.name.charAt(0).toUpperCase()}
          </Avatar>
          <Stack spacing={0.5}>
            <Typography variant="h1">{name}</Typography>
            <Stack direction="row" spacing={1}>
              <StatusChip label={user.active ? t.active : t.inactive} color={user.active ? 'success' : 'default'} />
              {!user.has_password && <StatusChip label={t.pendingPassword} color="warning" />}
            </Stack>
          </Stack>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {canUpdate && (
            <Button component={Link} href={`/usuarios/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {canUpdate && user.active && !user.has_password && (
            <Button variant="outlined" onClick={() => void run('resend-invite')} disabled={action.isPending}>
              {t.actions.resendInvite}
            </Button>
          )}
          {canUpdate && !isSelf && !user.active && (
            <Button variant="outlined" onClick={() => void run('activate')} disabled={action.isPending}>
              {t.actions.activate}
            </Button>
          )}
          {canUpdate && !isSelf && user.active && (
            <Button variant="outlined" color="warning" onClick={() => setConfirming('deactivate')}>
              {t.actions.deactivate}
            </Button>
          )}
          {canResetTwoFactor && (
            <Button variant="outlined" color="warning" onClick={() => setConfirming('resetTwoFactor')}>
              {t.actions.resetTwoFactor}
            </Button>
          )}
          {can('users.delete') && !isSelf && (
            <Button
              variant="outlined"
              color="error"
              startIcon={<DeleteOutline />}
              onClick={() => setConfirming('delete')}
            >
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      {limitReached && <PlanLimitNotice resource="users" />}
      {inUse && (
        <Alert severity="error" onClose={() => setInUse(null)}>
          {inUse}
        </Alert>
      )}
      <Grid container spacing={2}>
        <Grid size={{ xs: 12, md: 7 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Typography variant="h3" mb={2}>
                {t.data}
              </Typography>
              <Grid container spacing={2} component="dl" sx={{ m: 0 }}>
                {details.map(([label, value]) => (
                  <DetailItem key={label} label={label} value={value} />
                ))}
              </Grid>
            </CardContent>
          </Card>
        </Grid>
        <Grid size={{ xs: 12, md: 5 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Typography variant="h3" mb={2}>
                {t.sections.access}
              </Typography>
              <Typography variant="body2" color="text.secondary">
                {t.fields.role}
              </Typography>
              <Typography mb={2}>{user.role ?? t.noRole}</Typography>
              <Typography variant="body2" color="text.secondary">
                {t.twoFactor}
              </Typography>
              <Typography mb={2}>{user.two_factor_enabled ? t.twoFactorOn : t.twoFactorOff}</Typography>
              <Typography variant="body2" color="text.secondary">
                {t.fields.pharmacies}
              </Typography>
              {user.pharmacies.length === 0 ? (
                <Typography>{t.noPharmacies}</Typography>
              ) : (
                <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap mt={0.5}>
                  {user.pharmacies.map(pharmacy => (
                    <Chip key={pharmacy.id} label={pharmacy.name} size="small" />
                  ))}
                </Stack>
              )}
            </CardContent>
          </Card>
        </Grid>
      </Grid>
      {(canUpdate || isSelf) && (
        <FileList
          endpoint={`/users/${id}/files`}
          title={t.privateDocuments}
          canUpload={canUpdate}
          canDelete={canUpdate}
        />
      )}
      <ConfirmDialog
        open={confirming === 'deactivate'}
        title={t.deactivateTitle}
        message={t.deactivateConfirm(name)}
        confirmLabel={t.actions.deactivate}
        color="warning"
        loading={action.isPending}
        onConfirm={() => void run('deactivate')}
        onClose={() => setConfirming(null)}
      />
      <ConfirmDialog
        open={confirming === 'resetTwoFactor'}
        title={t.resetTwoFactorTitle}
        message={t.resetTwoFactorConfirm(name)}
        confirmLabel={t.actions.resetTwoFactor}
        color="warning"
        loading={resetTwoFactor.isPending}
        onConfirm={() => void onResetTwoFactor()}
        onClose={() => setConfirming(null)}
      />
      <ConfirmDialog
        open={confirming === 'delete'}
        title={t.deleteTitle}
        message={t.deleteConfirm(name)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={() => setConfirming(null)}
      />
    </Stack>
  )
}
