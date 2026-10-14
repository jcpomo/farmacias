'use client'

import { Box, Stack, Typography } from '@mui/material'

import { es } from '@/i18n/es'
import type { DashboardCounts } from '@/lib/api/types'

import { activeCentersHref, activeUsersHref } from './links'
import { StatCard } from './StatCard'

const t = es.dashboard.summary

/** Bloque «Resumen» (spec 6C §5.1): cada recuento solo si la API lo envía; sin ninguno, no se pinta. */
export function SummaryBlock({ counts, pharmacyId }: { counts: DashboardCounts; pharmacyId: number | null }) {
  const items = [
    { key: 'centers', label: t.centers, value: counts.centers, href: activeCentersHref(pharmacyId) },
    // El número de farmacias no cambia con el filtro (spec 6C §4): el enlace tampoco lo lleva.
    { key: 'pharmacies', label: t.pharmacies, value: counts.pharmacies, href: '/farmacias' },
    { key: 'users', label: t.users, value: counts.users, href: activeUsersHref(pharmacyId) },
  ].filter((item): item is typeof item & { value: number } => item.value !== null)

  if (items.length === 0) return null

  return (
    <Stack spacing={2} component="section" aria-labelledby="dashboard-summary">
      <Typography variant="h2" id="dashboard-summary">
        {t.title}
      </Typography>
      <Box display="grid" gap={2} gridTemplateColumns="repeat(auto-fill, minmax(160px, 1fr))">
        {items.map(item => (
          <StatCard key={item.key} label={item.label} value={item.value} href={item.href} />
        ))}
      </Box>
    </Stack>
  )
}
