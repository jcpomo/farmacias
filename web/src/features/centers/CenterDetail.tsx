'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import PictureAsPdfOutlined from '@mui/icons-material/PictureAsPdfOutlined'
import { Alert, Button, CircularProgress, Stack, Tab, Tabs, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { StatusChip } from '@/components/data/StatusChip'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { TabPanel, tabProps } from '@/components/navigation/TabPanel'
import { saveBlob } from '@/features/files/download'
import { FileList } from '@/features/files/FileList'
import { IncidentsTable } from '@/features/incidents/IncidentsTable'
import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useCenter, useCenterOptions, useDeleteCenter, useDownloadCenterReport } from './api'
import { CenterPharmacies } from './CenterPharmacies'
import { CenterLocationCard } from './CenterLocationCard'
import { CenterPhoto } from './CenterPhoto'
import { CenterSummary } from './CenterSummary'
import { CenterTechnicians } from './CenterTechnicians'
import { optionLabel, STATUS_COLORS } from './options'

const t = es.centers

type CenterTab = 'summary' | 'pharmacies' | 'technicians' | 'shipments' | 'incidents' | 'documents'

const places = (value: number | null) => (value === null ? es.common.empty : String(value))

export function CenterDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const [deleted, setDeleted] = useState(false)
  const { data: center, isPending, error, refetch } = useCenter(id, !deleted)
  const options = useCenterOptions()
  const remove = useDeleteCenter(id)
  const report = useDownloadCenterReport(id)
  const [tab, setTab] = useState<CenterTab>('summary')
  const [confirming, setConfirming] = useState(false)
  const [inUse, setInUse] = useState<string | null>(null)
  const { can } = usePermissions()

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !center) return <LoadError error={error} onRetry={refetch} />

  const onDelete = async () => {
    try {
      setInUse(null)
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/centros')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)

      // 409 RESOURCE_IN_USE: tiene albaranes sin cerrar. El mensaje de la API dice cuántos.
      if (apiError.code === 'RESOURCE_IN_USE') setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }

  const download = async () => {
    try {
      const { blob, filename } = await report.mutateAsync()
      saveBlob(blob, filename)
    } catch {
      // La respuesta de error llega como blob (no se puede leer su mensaje): aviso genérico.
      enqueueSnackbar(t.reportError, { variant: 'error' })
    }
  }

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'center' }}
        spacing={2}
      >
        <Stack direction="row" spacing={2} alignItems="center">
          <CenterPhoto center={center} />
          <Stack spacing={0.5}>
            <Typography variant="h1">{center.nombre_centro}</Typography>
            <Stack direction="row" spacing={1} alignItems="center">
              <StatusChip
                label={optionLabel(options.data, 'estados_centro', center.status)}
                color={STATUS_COLORS[center.status]}
              />
              <Typography variant="body2" color="text.secondary">
                {t.occupancy(places(center.plazas_ocupadas), places(center.plazas_autorizadas))}
              </Typography>
            </Stack>
          </Stack>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {center.can.update && (
            <Button component={Link} href={`/centros/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {center.can.download_report && (
            <Button
              variant="outlined"
              startIcon={<PictureAsPdfOutlined />}
              onClick={() => void download()}
              disabled={report.isPending}
            >
              {t.downloadReport}
            </Button>
          )}
          {center.can.delete && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setConfirming(true)}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      {inUse && (
        <Alert severity="error" onClose={() => setInUse(null)}>
          {inUse}
        </Alert>
      )}
      <Tabs value={tab} onChange={(_, value: CenterTab) => setTab(value)} variant="scrollable" allowScrollButtonsMobile>
        <Tab value="summary" label={t.tabs.summary} {...tabProps('center', 'summary')} />
        <Tab value="pharmacies" label={t.tabs.pharmacies} {...tabProps('center', 'pharmacies')} />
        {/* Sin `users.view` la API envía `technicians: []` y no hay candidatos: la pestaña no existe. */}
        {can('users.view') && (
          <Tab value="technicians" label={t.tabs.technicians} {...tabProps('center', 'technicians')} />
        )}
        {can('shipments.view') && (
          <Tab value="shipments" label={t.tabs.shipments} {...tabProps('center', 'shipments')} />
        )}
        {can('incidents.view') && (
          <Tab value="incidents" label={t.tabs.incidents} {...tabProps('center', 'incidents')} />
        )}
        <Tab value="documents" label={t.tabs.documents} {...tabProps('center', 'documents')} />
      </Tabs>
      <TabPanel idPrefix="center" value="summary" current={tab}>
        <Stack spacing={2}>
          <CenterLocationCard center={center} />
          <CenterSummary center={center} options={options.data} />
        </Stack>
      </TabPanel>
      <TabPanel idPrefix="center" value="pharmacies" current={tab}>
        <CenterPharmacies center={center} />
      </TabPanel>
      {can('users.view') && (
        <TabPanel idPrefix="center" value="technicians" current={tab}>
          <CenterTechnicians center={center} />
        </TabPanel>
      )}
      {can('shipments.view') && (
        <TabPanel idPrefix="center" value="shipments" current={tab}>
          <ShipmentsTable fixed={{ centerId: id }} />
        </TabPanel>
      )}
      {can('incidents.view') && (
        <TabPanel idPrefix="center" value="incidents" current={tab}>
          <IncidentsTable centerId={id} />
        </TabPanel>
      )}
      <TabPanel idPrefix="center" value="documents" current={tab}>
        <FileList
          endpoint={`/centers/${id}/files`}
          canUpload={center.can.manage_documents}
          canDelete={center.can.manage_documents}
        />
      </TabPanel>
      <ConfirmDialog
        open={confirming}
        title={t.deleteTitle}
        message={t.deleteConfirm(center.nombre_centro)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={() => setConfirming(false)}
      />
    </Stack>
  )
}
