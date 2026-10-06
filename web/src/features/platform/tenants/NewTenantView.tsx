'use client'

import { Alert, CircularProgress, Stack, Typography } from '@mui/material'

import { useDemoRequest } from '@/features/platform/demo-requests/api'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'

import { demoToTenantDefaults, emptyTenantCreate } from './schemas'
import { TenantForm } from './TenantForm'

export function NewTenantView({ demoId }: { demoId?: number }) {
  const demo = useDemoRequest(demoId)

  const converted = demo.data?.status === 'converted'
  const prefill = demo.data && !converted ? demo.data : undefined

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.platform.tenants.new}</Typography>
      {demo.error && (
        <Alert severity="error">
          {es.platform.tenants.demoLoadError} {toApiError(demo.error).message}
        </Alert>
      )}
      {converted && <Alert severity="warning">{es.platform.tenants.demoAlreadyConverted}</Alert>}
      {demoId !== undefined && demo.isPending ? (
        <CircularProgress />
      ) : (
        <TenantForm
          defaultValues={prefill ? demoToTenantDefaults(prefill) : emptyTenantCreate}
          demoLabel={prefill ? es.platform.tenants.fromDemo(prefill.pharmacy_name) : undefined}
        />
      )}
    </Stack>
  )
}
