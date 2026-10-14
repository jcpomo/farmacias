'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Box, Button, FormControlLabel, Stack, Switch, TextField, Typography } from '@mui/material'
import type { GridSortModel } from '@mui/x-data-grid'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { useCenterChoices } from '@/features/centers/api'
import { es } from '@/i18n/es'
import { usePermissions } from '@/lib/auth/usePermissions'

import { EMPTY_INCIDENT_FILTERS, useIncidents, type IncidentFilters } from './api'
import { HIDDEN_INCIDENT_FIELDS, incidentColumns } from './columns'
import { STATUS_OPTIONS } from './labels'

const t = es.incidents

/** Orden por defecto de la API (contrato 6B-1): la fecha de la incidencia, de la más reciente a la más antigua. */
export const INCIDENT_SORT: GridSortModel = [{ field: 'incident_date', sort: 'desc' }]

/**
 * Listado de incidencias (spec §6.1). Con `centerId` es la pestaña «Incidencias» de la ficha del centro (spec §6.5): sin
 * título ni filtro de centro, y «Nueva incidencia» llega al alta con ese centro elegido. `initialFilters` llega de la
 * URL (enlaces del panel, spec 6C §5.1).
 */
export function IncidentsTable({
  centerId,
  initialFilters,
}: {
  centerId?: number
  initialFilters?: Partial<IncidentFilters>
}) {
  const router = useRouter()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const embedded = centerId !== undefined
  const list = useServerList<IncidentFilters>({
    filters: { ...EMPTY_INCIDENT_FILTERS, ...initialFilters, ...(embedded ? { center_id: String(centerId) } : {}) },
    sort: INCIDENT_SORT,
  })
  const query = useIncidents(list.params)
  // `GET /centers` exige `centers.view`: sin él no se pide ni se ofrece el filtro.
  const showCenterFilter = !embedded && can('centers.view')
  const centers = useCenterChoices(showCenterFilter)
  const newHref = embedded ? `/incidencias/nueva?center_id=${centerId}` : '/incidencias/nueva'

  const setFrom = (value: string) => {
    list.setFilter('from', value)
    // Un rango al revés no devolvería nada: se suelta el otro extremo.
    if (value && list.filters.to && list.filters.to < value) list.setFilter('to', '')
  }

  const setTo = (value: string) => {
    list.setFilter('to', value)
    if (value && list.filters.from && list.filters.from > value) list.setFilter('from', '')
  }

  // El alta elige el centro de `GET /centers`, que exige `centers.view`: sin él no se ofrece.
  const newButton = can('incidents.create') && can('centers.view') && (
    <Button component={Link} href={newHref} variant="contained" startIcon={<AddOutlined />}>
      {t.new}
    </Button>
  )

  const table = (
    <DataTable
      label={t.title}
      list={list}
      query={query}
      columns={incidentColumns}
      hiddenFields={HIDDEN_INCIDENT_FIELDS}
      onRowClick={row => router.push(`/incidencias/${row.id}`)}
      toolbar={
        <>
          <FilterSelect
            label={es.common.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
          {showCenterFilter && (
            <FilterSelect
              label={t.filters.center}
              value={list.filters.center_id}
              options={(centers.data ?? []).map(center => ({ value: String(center.id), label: center.nombre_centro }))}
              onChange={value => list.setFilter('center_id', value)}
            />
          )}
          {!embedded && (
            <FilterSelect
              label={t.filters.pharmacy}
              value={list.filters.pharmacy_id}
              options={(session?.account?.pharmacies ?? []).map(pharmacy => ({
                value: String(pharmacy.id),
                label: pharmacy.name,
              }))}
              onChange={value => list.setFilter('pharmacy_id', value)}
            />
          )}
          <TextField
            type="date"
            label={t.filters.dateFrom}
            value={list.filters.from}
            onChange={event => setFrom(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: list.filters.to || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          <TextField
            type="date"
            label={t.filters.dateTo}
            value={list.filters.to}
            onChange={event => setTo(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: list.filters.from || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          <FormControlLabel
            label={t.filters.mine}
            control={
              <Switch
                checked={list.filters.mine === 'true'}
                onChange={(_, checked) => list.setFilter('mine', checked ? 'true' : '')}
              />
            }
          />
        </>
      }
    />
  )

  if (embedded)
    return (
      <Stack spacing={2}>
        {newButton && <Box>{newButton}</Box>}
        {table}
      </Stack>
    )

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {newButton}
      </Stack>
      {table}
    </Stack>
  )
}
