'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, FormControlLabel, Stack, Switch, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { useCenterChoices } from '@/features/centers/api'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { ShipmentListItem } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import {
  EMPTY_SHIPMENT_FILTERS,
  useDriverChoices,
  useForceDeleteShipment,
  useRestoreShipment,
  useShipments,
  type ShipmentFilters,
} from './api'
import { shipmentColumns } from './columns'
import { ForceDeleteDialog } from './ForceDeleteDialog'
import { STATUS_OPTIONS, TYPE_OPTIONS } from './labels'

const t = es.shipments

export type FixedShipmentFilter = { pharmacyId?: number; centerId?: number }

/**
 * Listado de albaranes. Con `fixed` es la pestaña «Albaranes» de una farmacia o un centro: sin título, alta ni
 * papelera, y sin el filtro que queda fijo (spec §4). `initialFilters` llega de la URL (enlaces del panel, spec 6C §5.1).
 */
export function ShipmentsTable({
  fixed,
  initialFilters,
}: {
  fixed?: FixedShipmentFilter
  initialFilters?: Partial<ShipmentFilters>
}) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const embedded = fixed !== undefined
  const list = useServerList<ShipmentFilters>({
    filters: {
      ...EMPTY_SHIPMENT_FILTERS,
      ...initialFilters,
      ...(fixed?.pharmacyId === undefined ? {} : { pharmacy_id: String(fixed.pharmacyId) }),
      ...(fixed?.centerId === undefined ? {} : { center_id: String(fixed.centerId) }),
    },
  })
  const query = useShipments(list.params)
  const showPharmacyFilter = fixed?.pharmacyId === undefined
  // `GET /centers` y `GET /users` exigen su permiso: sin él (un conductor) no se piden ni se ofrece el filtro.
  const showCenterFilter = fixed?.centerId === undefined && can('centers.view')
  const showDriverFilter = can('users.view')
  const centers = useCenterChoices(showCenterFilter)
  const drivers = useDriverChoices(showDriverFilter)
  const restore = useRestoreShipment()
  const forceDelete = useForceDeleteShipment()
  const [purging, setPurging] = useState<ShipmentListItem | null>(null)
  const trashed = list.filters.trashed === 'only'

  const setDateFrom = (value: string) => {
    list.setFilter('date_from', value)
    // Un rango al revés no devolvería nada: se suelta el otro extremo.
    if (value && list.filters.date_to && list.filters.date_to < value) list.setFilter('date_to', '')
  }

  const setDateTo = (value: string) => {
    list.setFilter('date_to', value)
    if (value && list.filters.date_from && list.filters.date_from > value) list.setFilter('date_from', '')
  }

  const runRestore = async (row: ShipmentListItem) => {
    try {
      await restore.mutateAsync({ id: row.id })
      enqueueSnackbar(t.restored(row.code), { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const runForceDelete = async (row: ShipmentListItem) => {
    try {
      await forceDelete.mutateAsync({ id: row.id })
      setPurging(null)
      enqueueSnackbar(t.forceDeleted(row.code), { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    }
  }

  const { columns, hiddenFields } = shipmentColumns({
    trashed,
    onRestore: can('shipments.restore') ? row => void runRestore(row) : undefined,
    onForceDelete: can('shipments.force_delete') ? setPurging : undefined,
    busy: restore.isPending || forceDelete.isPending,
  })

  const table = (
    <DataTable
      label={t.title}
      list={list}
      query={query}
      columns={columns}
      hiddenFields={hiddenFields}
      onRowClick={trashed ? undefined : row => router.push(`/albaranes/${row.id}`)}
      toolbar={
        <>
          <FilterSelect
            label={es.common.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
          <FilterSelect
            label={t.filters.type}
            value={list.filters.type}
            options={TYPE_OPTIONS}
            onChange={value => list.setFilter('type', value)}
          />
          {showPharmacyFilter && (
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
          {showCenterFilter && (
            <FilterSelect
              label={t.filters.center}
              value={list.filters.center_id}
              options={(centers.data ?? []).map(center => ({ value: String(center.id), label: center.nombre_centro }))}
              onChange={value => list.setFilter('center_id', value)}
            />
          )}
          {showDriverFilter && (
            <FilterSelect
              label={t.filters.driver}
              value={list.filters.driver_id}
              options={(drivers.data ?? []).map(driver => ({ value: String(driver.id), label: driver.name }))}
              onChange={value => list.setFilter('driver_id', value)}
            />
          )}
          <TextField
            type="date"
            label={t.filters.dateFrom}
            value={list.filters.date_from}
            onChange={event => setDateFrom(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { max: list.filters.date_to || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          <TextField
            type="date"
            label={t.filters.dateTo}
            value={list.filters.date_to}
            onChange={event => setDateTo(event.target.value)}
            slotProps={{ inputLabel: { shrink: true }, htmlInput: { min: list.filters.date_from || undefined } }}
            sx={{ maxWidth: 180 }}
          />
          {!embedded && can('shipments.delete') && (
            <FormControlLabel
              label={t.showTrashed}
              control={
                <Switch checked={trashed} onChange={(_, checked) => list.setFilter('trashed', checked ? 'only' : '')} />
              }
            />
          )}
        </>
      }
    />
  )

  if (embedded) return table

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {can('shipments.create') && (
          <Button component={Link} href="/albaranes/nuevo" variant="contained" startIcon={<AddOutlined />}>
            {t.new}
          </Button>
        )}
      </Stack>
      {table}
      {purging && (
        <ForceDeleteDialog
          key={purging.id}
          code={purging.code}
          loading={forceDelete.isPending}
          onConfirm={() => void runForceDelete(purging)}
          onClose={() => setPurging(null)}
        />
      )}
    </Stack>
  )
}
