'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Card, CardContent, CircularProgress, Grid, Stack, TextField, Typography } from '@mui/material'
import { useQueryClient } from '@tanstack/react-query'
import { useSnackbar } from 'notistack'
import { useEffect, useState } from 'react'
import { useForm } from 'react-hook-form'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { StatusChip } from '@/components/data/StatusChip'
import { es } from '@/i18n/es'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { toApiError } from '@/lib/api/errors'
import type { Tenant } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import { tenantKeys, useTenant, useTenantAction, useUpdateTenant, type TenantAction } from './api'
import { TenantBillingCard } from './TenantBillingCard'
import { TENANT_UPDATE_FIELDS, tenantUpdateSchema, type TenantUpdateInput } from './schemas'
import { TENANT_STATUS_COLOR } from './status'

const t = es.platform.tenants

const ACTIONS: Record<
  TenantAction,
  { label: string; confirm: string; color: 'primary' | 'error' | 'warning'; allowedFrom: Tenant['status'][] }
> = {
  suspend: { label: t.actions.suspend, confirm: t.actions.suspendConfirm, color: 'warning', allowedFrom: ['active'] },
  reactivate: {
    label: t.actions.reactivate,
    confirm: t.actions.reactivateConfirm,
    color: 'primary',
    allowedFrom: ['suspended', 'cancelled'],
  },
  cancel: {
    label: t.actions.cancel,
    confirm: t.actions.cancelConfirm,
    color: 'error',
    allowedFrom: ['active', 'suspended'],
  },
}

function toForm(tenant: Tenant): TenantUpdateInput {
  return {
    name: tenant.name,
    cif: tenant.cif ?? '',
    contact_email: tenant.contact_email,
    contact_phone: tenant.contact_phone ?? '',
    notes: tenant.notes ?? '',
  }
}

export function TenantDetail({ id }: { id: number }) {
  const { enqueueSnackbar } = useSnackbar()
  const queryClient = useQueryClient()
  const [purged, setPurged] = useState(false)
  const { data: tenant, isPending, error } = useTenant(id, !purged)
  const update = useUpdateTenant(id)
  const action = useTenantAction(id)
  const [pending, setPending] = useState<TenantAction | null>(null)
  const { register, handleSubmit, formState, setError, reset } = useForm<TenantUpdateInput>({
    resolver: zodResolver(tenantUpdateSchema),
  })

  useEffect(() => {
    if (tenant && !formState.isDirty) reset(toForm(tenant))
  }, [tenant, reset, formState.isDirty])

  if (isPending) return <CircularProgress />
  if (error || !tenant) return <Alert severity="error">{toApiError(error).message}</Alert>

  const onSubmit = handleSubmit(async values => {
    try {
      const updated = await update.mutateAsync(values)
      reset(toForm(updated))
      enqueueSnackbar(t.updated, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)
      if (!applyFieldErrors(apiError, setError, TENANT_UPDATE_FIELDS))
        enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const runAction = async () => {
    if (!pending) return

    try {
      await action.mutateAsync(pending)
      enqueueSnackbar(t.actions.done, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
      void queryClient.invalidateQueries({ queryKey: tenantKeys.detail(id) })
    } finally {
      setPending(null)
    }
  }

  const fields: { name: keyof TenantUpdateInput; label: string; md: number; multiline?: boolean }[] = [
    { name: 'name', label: t.name, md: 6 },
    { name: 'cif', label: t.cif, md: 6 },
    { name: 'contact_email', label: t.contactEmail, md: 6 },
    { name: 'contact_phone', label: t.contactPhone, md: 6 },
    { name: 'notes', label: t.notes, md: 12, multiline: true },
  ]

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', sm: 'row' }}
        justifyContent="space-between"
        alignItems={{ sm: 'center' }}
        spacing={2}
      >
        <Stack direction="row" spacing={2} alignItems="center">
          <Typography variant="h1">{tenant.name}</Typography>
          <StatusChip label={t.status[tenant.status]} color={TENANT_STATUS_COLOR[tenant.status]} />
        </Stack>
        <Stack direction="row" spacing={1}>
          {(Object.keys(ACTIONS) as TenantAction[])
            .filter(key => ACTIONS[key].allowedFrom.includes(tenant.status))
            .map(key => (
              <Button key={key} variant="outlined" color={ACTIONS[key].color} onClick={() => setPending(key)}>
                {ACTIONS[key].label}
              </Button>
            ))}
        </Stack>
      </Stack>
      <Typography color="text.secondary">
        {es.common.createdAt}: {formatDate(tenant.created_at)} · {t.pharmacies}: {tenant.pharmacies_count} · {t.users}:{' '}
        {tenant.users_count}
      </Typography>
      <Card component="form" onSubmit={onSubmit} noValidate>
        <CardContent>
          <Grid container spacing={2}>
            {fields.map(field => (
              <Grid key={field.name} size={{ xs: 12, md: field.md }}>
                <TextField
                  label={field.label}
                  multiline={field.multiline}
                  minRows={field.multiline ? 3 : undefined}
                  {...register(field.name)}
                  error={!!formState.errors[field.name]}
                  helperText={formState.errors[field.name]?.message}
                />
              </Grid>
            ))}
          </Grid>
          <Stack direction="row" justifyContent="flex-end" mt={2}>
            <Button type="submit" variant="contained" disabled={formState.isSubmitting || !formState.isDirty}>
              {es.common.save}
            </Button>
          </Stack>
        </CardContent>
      </Card>
      <TenantBillingCard tenant={tenant} onPurged={() => setPurged(true)} />
      <ConfirmDialog
        open={pending !== null}
        title={pending ? ACTIONS[pending].label : ''}
        message={pending ? ACTIONS[pending].confirm : ''}
        confirmLabel={pending ? ACTIONS[pending].label : es.common.confirm}
        color={pending ? ACTIONS[pending].color : 'primary'}
        loading={action.isPending}
        onConfirm={() => void runAction()}
        onClose={() => setPending(null)}
      />
    </Stack>
  )
}
