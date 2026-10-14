'use client'

import { Box, Skeleton, Stack, Typography } from '@mui/material'
import { useRouter } from 'next/navigation'

import { FilterSelect } from '@/components/data/FilterSelect'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { hrefWithQuery } from '@/lib/api/urlFilters'

import { useDashboard } from './api'
import { IncidentsBlock } from './IncidentsBlock'
import { ShipmentsBlock } from './ShipmentsBlock'
import { SummaryBlock } from './SummaryBlock'

const t = es.dashboard

/**
 * Panel de inicio (spec 6C §5.1). La farmacia elegida va en la URL (`?farmacia=`; la página la valida contra las de la
 * sesión) y forma parte de la clave de la query. Cada bloque sale solo si la API no lo envía `null`.
 */
export function DashboardView({
  greeting,
  pharmacies,
  pharmacyId,
}: {
  greeting: string
  pharmacies: readonly { id: number; name: string }[]
  pharmacyId: number | null
}) {
  const router = useRouter()
  const query = useDashboard(pharmacyId)
  const data = query.data

  return (
    <Stack spacing={3}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{greeting}</Typography>
        {pharmacies.length > 1 && (
          <FilterSelect
            label={t.pharmacy}
            allLabel={t.allPharmacies}
            value={pharmacyId === null ? '' : String(pharmacyId)}
            options={pharmacies.map(pharmacy => ({ value: String(pharmacy.id), label: pharmacy.name }))}
            onChange={value => router.replace(hrefWithQuery('/', { farmacia: value }), { scroll: false })}
          />
        )}
      </Stack>
      {data === undefined ? (
        query.error ? (
          <LoadError error={query.error} onRetry={query.refetch} />
        ) : (
          <Box aria-busy="true" aria-label={es.common.loading} display="grid" gap={2}>
            <Skeleton variant="rounded" height={160} />
            <Skeleton variant="rounded" height={160} />
            <Skeleton variant="rounded" height={120} />
          </Box>
        )
      ) : (
        <>
          {/* Un refresco fallido conserva el último panel (TanStack guarda `data`) y lo avisa encima. */}
          {query.error ? <LoadError error={query.error} onRetry={query.refetch} /> : null}
          {data.shipments && (
            <ShipmentsBlock data={data.shipments} pharmacyId={pharmacyId} now={new Date(query.dataUpdatedAt)} />
          )}
          {data.incidents && <IncidentsBlock data={data.incidents} pharmacyId={pharmacyId} />}
          <SummaryBlock counts={data.counts} pharmacyId={pharmacyId} />
        </>
      )}
    </Stack>
  )
}
