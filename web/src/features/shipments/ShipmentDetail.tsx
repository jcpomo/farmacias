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
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { formatDateTime } from '@/lib/format'

import { useDeleteShipment, useDownloadShipmentPdf, useShipment, useShipmentTransition } from './api'
import { DeliverDialog } from './dialogs/DeliverDialog'
import { DepartDialog } from './dialogs/DepartDialog'
import { ReasonDialog } from './dialogs/ReasonDialog'
import { ReturnDialog } from './dialogs/ReturnDialog'
import { TemperatureDialog } from './dialogs/TemperatureDialog'
import { STATUS_COLORS, statusLabel, typeLabel } from './labels'
import { ShipmentDelivery } from './ShipmentDelivery'
import { ShipmentHistory } from './ShipmentHistory'
import { ShipmentItemsTable } from './ShipmentItemsTable'
import { ShipmentPhotos } from './ShipmentPhotos'
import { ShipmentSummary } from './ShipmentSummary'
import { ShipmentTemperatures } from './ShipmentTemperatures'
import { ShipmentTimeline } from './ShipmentTimeline'

const t = es.shipments

type ShipmentTab = 'summary' | 'items' | 'temperatures' | 'photos' | 'delivery' | 'history'
type OpenDialog = 'publish' | 'depart' | 'deliver' | 'fail' | 'return' | 'cancel' | 'temperature' | 'delete' | null

export function ShipmentDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const [deleted, setDeleted] = useState(false)
  const { data: shipment, isPending, error, refetch } = useShipment(id, !deleted)
  const transition = useShipmentTransition(id)
  const remove = useDeleteShipment(id)
  const pdf = useDownloadShipmentPdf(id)
  const [tab, setTab] = useState<ShipmentTab>('summary')
  const [dialog, setDialog] = useState<OpenDialog>(null)

  if (isPending) return <CircularProgress aria-label={es.common.loading} />
  if (error || !shipment) return <LoadError error={error} onRetry={refetch} />

  const can = shipment.abilities
  // Sin firma no hay pestaña «Entrega»: si estaba elegida (p. ej. tras restaurar), se vuelve al resumen.
  const currentTab: ShipmentTab = tab === 'delivery' && !shipment.signature ? 'summary' : tab
  const close = () => setDialog(null)

  const askPublish = () => {
    // `abilities.publish` no mira el conductor; sin él la API respondería 422 en `driver_id`.
    if (!shipment.driver) enqueueSnackbar(t.publishNeedsDriver, { variant: 'warning' })
    else setDialog('publish')
  }

  const publish = async () => {
    try {
      await transition.mutateAsync({ action: 'publish' })
      enqueueSnackbar(t.done.publish, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)
      enqueueSnackbar(apiError.fieldErrors.driver_id?.[0] ?? apiError.message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/albaranes')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
    } finally {
      close()
    }
  }

  const download = async () => {
    try {
      const { blob, filename } = await pdf.mutateAsync(shipment.code)
      saveBlob(blob, filename)
    } catch {
      // La respuesta de error llega como blob (no se puede leer su mensaje): aviso genérico.
      enqueueSnackbar(t.pdfError, { variant: 'error' })
    }
  }

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        justifyContent="space-between"
        alignItems={{ md: 'flex-start' }}
        spacing={2}
      >
        <Stack spacing={0.5}>
          <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
            <Typography variant="h1">{shipment.code}</Typography>
            <StatusChip label={statusLabel(shipment.status)} color={STATUS_COLORS[shipment.status]} />
            <Typography color="text.secondary">{typeLabel(shipment.type)}</Typography>
          </Stack>
          <Typography>{t.route(shipment.pharmacy.name, shipment.center?.name ?? t.noCenter)}</Typography>
          <Typography variant="body2" color="text.secondary">
            {t.headerMeta(shipment.driver?.name ?? t.noDriver, formatDateTime(shipment.scheduled_at))}
          </Typography>
        </Stack>
        <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
          {can.publish && (
            <Button variant="contained" onClick={askPublish}>
              {t.actions.publish}
            </Button>
          )}
          {can.depart && (
            <Button variant="contained" onClick={() => setDialog('depart')}>
              {t.actions.depart}
            </Button>
          )}
          {can.deliver && (
            <Button variant="contained" color="success" onClick={() => setDialog('deliver')}>
              {t.actions.deliver}
            </Button>
          )}
          {can.fail && (
            <Button variant="outlined" color="error" onClick={() => setDialog('fail')}>
              {t.actions.fail}
            </Button>
          )}
          {can.return && (
            <Button variant="outlined" color="warning" onClick={() => setDialog('return')}>
              {t.actions.return}
            </Button>
          )}
          {can.cancel && (
            <Button variant="outlined" color="warning" onClick={() => setDialog('cancel')}>
              {t.actions.cancel}
            </Button>
          )}
          {can.update && (
            <Button component={Link} href={`/albaranes/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {can.download_pdf && (
            <Button
              variant="outlined"
              startIcon={<PictureAsPdfOutlined />}
              onClick={() => void download()}
              disabled={pdf.isPending}
            >
              {t.actions.pdf}
            </Button>
          )}
          {can.delete && (
            <Button variant="outlined" color="error" startIcon={<DeleteOutline />} onClick={() => setDialog('delete')}>
              {es.common.delete}
            </Button>
          )}
        </Stack>
      </Stack>
      {shipment.deleted_at && <Alert severity="warning">{t.trashedNotice}</Alert>}
      <ShipmentTimeline shipment={shipment} />
      <Tabs
        value={currentTab}
        onChange={(_, value: ShipmentTab) => setTab(value)}
        variant="scrollable"
        allowScrollButtonsMobile
      >
        <Tab value="summary" label={t.tabs.summary} {...tabProps('shipment', 'summary')} />
        <Tab value="items" label={t.tabs.items} {...tabProps('shipment', 'items')} />
        <Tab value="temperatures" label={t.tabs.temperatures} {...tabProps('shipment', 'temperatures')} />
        <Tab value="photos" label={t.tabs.photos} {...tabProps('shipment', 'photos')} />
        {shipment.signature && <Tab value="delivery" label={t.tabs.delivery} {...tabProps('shipment', 'delivery')} />}
        <Tab value="history" label={t.tabs.history} {...tabProps('shipment', 'history')} />
      </Tabs>
      <TabPanel idPrefix="shipment" value="summary" current={currentTab}>
        <ShipmentSummary shipment={shipment} />
      </TabPanel>
      <TabPanel idPrefix="shipment" value="items" current={currentTab}>
        <ShipmentItemsTable items={shipment.items} />
      </TabPanel>
      <TabPanel idPrefix="shipment" value="temperatures" current={currentTab}>
        <ShipmentTemperatures shipment={shipment} onAdd={() => setDialog('temperature')} />
      </TabPanel>
      <TabPanel idPrefix="shipment" value="photos" current={currentTab}>
        <ShipmentPhotos shipment={shipment} />
      </TabPanel>
      {shipment.signature && (
        <TabPanel idPrefix="shipment" value="delivery" current={currentTab}>
          <ShipmentDelivery signature={shipment.signature} />
        </TabPanel>
      )}
      <TabPanel idPrefix="shipment" value="history" current={currentTab}>
        <ShipmentHistory history={shipment.status_history} />
      </TabPanel>
      {dialog === 'depart' && <DepartDialog shipment={shipment} onClose={close} />}
      {dialog === 'deliver' && <DeliverDialog shipment={shipment} onClose={close} />}
      {(dialog === 'fail' || dialog === 'cancel') && (
        <ReasonDialog key={dialog} action={dialog} shipment={shipment} onClose={close} />
      )}
      {dialog === 'return' && <ReturnDialog shipment={shipment} onClose={close} />}
      {dialog === 'temperature' && <TemperatureDialog shipment={shipment} onClose={close} />}
      <ConfirmDialog
        open={dialog === 'publish'}
        title={t.publishTitle}
        message={t.publishConfirm(shipment.code, shipment.driver?.name ?? t.noDriver)}
        confirmLabel={t.actions.publish}
        loading={transition.isPending}
        onConfirm={() => void publish()}
        onClose={close}
      />
      <ConfirmDialog
        open={dialog === 'delete'}
        title={t.deleteTitle}
        message={t.deleteConfirm(shipment.code)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={close}
      />
    </Stack>
  )
}
