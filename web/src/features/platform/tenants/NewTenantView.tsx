'use client'

import { Alert, CircularProgress, Stack, Typography } from '@mui/material'
import { useQuery } from '@tanstack/react-query'

import { toApiError } from '@/lib/api/errors'
import { es } from '@/i18n/es'
import type { DemoRequest } from '@/lib/api/types'
import { useApi } from '@/lib/api/useApi'

import { demoToTenantDefaults, emptyTenantCreate } from './schemas'
import { TenantForm } from './TenantForm'

export function NewTenantView({ demoId }: { demoId?: number }) {
  const api = useApi()
  const demo = useQuery({
    queryKey: ['platform', 'demo-requests', 'detail', demoId],
    queryFn: async () => (await api.get<{ data: DemoRequest }>(`/platform/demo-requests/${demoId}`)).data.data,
    enabled: demoId !== undefined,
  })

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
