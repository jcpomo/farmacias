'use client'

import { CircularProgress, Stack, Typography } from '@mui/material'
import { useQuery } from '@tanstack/react-query'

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

  return (
    <Stack spacing={3}>
      <Typography variant="h1">{es.platform.tenants.new}</Typography>
      {demoId !== undefined && demo.isPending ? (
        <CircularProgress />
      ) : (
        <TenantForm
          defaultValues={demo.data ? demoToTenantDefaults(demo.data) : emptyTenantCreate}
          demoLabel={demo.data ? es.platform.tenants.fromDemo(demo.data.pharmacy_name) : undefined}
        />
      )}
    </Stack>
  )
}
