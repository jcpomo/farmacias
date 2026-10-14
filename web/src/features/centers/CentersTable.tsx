'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, FormControlLabel, Stack, Switch, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { useServerList } from '@/components/data/useServerList'
import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { InviteCenterButton } from '@/features/centerInvitations/InviteCenterButton'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { CenterListItem } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import { EMPTY_CENTER_FILTERS, useCenterOptions, useCenters, useRestoreCenter, type CenterFilters } from './api'
import { centerColumns } from './columns'
import { RestorePharmaciesDialog } from './RestorePharmaciesDialog'

const t = es.centers

/** `initialFilters` llega de la URL (enlace «Centros activos» del panel, spec 6C §5.1). */
export function CentersTable({ initialFilters }: { initialFilters?: Partial<CenterFilters> }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const options = useCenterOptions()
  const list = useServerList<CenterFilters>({ filters: { ...EMPTY_CENTER_FILTERS, ...initialFilters } })
  const query = useCenters(list.params)
  const restore = useRestoreCenter()
  const [picking, setPicking] = useState<{ center: CenterListItem; message: string } | null>(null)
  const [limitReached, setLimitReached] = useState(false)
  const trashed = list.filters.trashed === 'only'
  const pharmacies = session?.account?.pharmacies ?? []

  const runRestore = async (center: CenterListItem, pharmacyIds?: number[]) => {
    setLimitReached(false)

    try {
      await restore.mutateAsync({ id: center.id, pharmacyIds })
      setPicking(null)
      enqueueSnackbar(t.restored(center.nombre_centro), { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)
      const pharmacyMessage = apiError.fieldErrors.pharmacy_ids?.[0]

      if (apiError.code === 'PLAN_LIMIT_REACHED') {
        setPicking(null)
        setLimitReached(true)
      } else if (pharmacyMessage) {
        // Se borraron sus farmacias mientras estaba en la papelera: la API pide elegir otras (spec §3.3).
        setPicking({ center, message: pharmacyMessage })
      } else {
        enqueueSnackbar(apiError.message, { variant: 'error' })
      }
    }
  }

  const { columns, hiddenFields } = centerColumns({
    options: options.data,
    trashed,
    onRestore: center => void runRestore(center),
    restoring: restore.isPending,
  })

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {can('centers.create') && (
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1}>
            <Button component={Link} href="/centros/invitaciones">
              {es.centerInvitations.manage}
            </Button>
            <InviteCenterButton />
            <Button component={Link} href="/centros/nuevo" variant="contained" startIcon={<AddOutlined />}>
              {t.new}
            </Button>
          </Stack>
        )}
      </Stack>
      {limitReached && <PlanLimitNotice resource="centers" />}
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        hiddenFields={hiddenFields}
        onRowClick={trashed ? undefined : row => router.push(`/centros/${row.id}`)}
        toolbar={
          <>
            <FilterSelect
              label={es.common.status}
              // Sin las opciones aún cargadas, un estado de la URL quedaría fuera de la lista (aviso de MUI).
              value={options.data ? list.filters.status : ''}
              options={options.data?.estados_centro ?? []}
              onChange={value => list.setFilter('status', value)}
            />
            <FilterSelect
              label={t.filterPharmacy}
              value={list.filters.pharmacy}
              options={pharmacies.map(pharmacy => ({ value: String(pharmacy.id), label: pharmacy.name }))}
              onChange={value => list.setFilter('pharmacy', value)}
            />
            {can('centers.delete') && (
              <FormControlLabel
                label={t.showTrashed}
                control={
                  <Switch
                    checked={trashed}
                    onChange={(_, checked) => list.setFilter('trashed', checked ? 'only' : '')}
                  />
                }
              />
            )}
          </>
        }
      />
      {picking && (
        <RestorePharmaciesDialog
          key={picking.center.id}
          message={picking.message}
          pharmacies={pharmacies}
          loading={restore.isPending}
          onConfirm={pharmacyIds => void runRestore(picking.center, pharmacyIds)}
          onClose={() => setPicking(null)}
        />
      )}
    </Stack>
  )
}
