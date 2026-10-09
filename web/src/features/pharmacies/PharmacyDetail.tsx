'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Alert, Button, CircularProgress, Stack, Tab, Tabs, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { ShipmentsTable } from '@/features/shipments/ShipmentsTable'
import { TabPanel, tabProps } from '@/components/navigation/TabPanel'
import { PharmacyCentersTable } from '@/features/centers/PharmacyCentersTable'
import { FileList } from '@/features/files/FileList'
import { UsersTable } from '@/features/users/UsersTable'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useDeletePharmacy, usePharmacy } from './api'
import { PharmacySummary } from './PharmacySummary'

const t = es.pharmacies

type PharmacyTab = 'summary' | 'users' | 'centers' | 'shipments' | 'documents'

export function PharmacyDetail({ id }: { id: number }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const { can } = usePermissions()
  const [deleted, setDeleted] = useState(false)
  const { data: pharmacy, isPending, error, refetch } = usePharmacy(id, !deleted)
  const remove = useDeletePharmacy(id)
  const [tab, setTab] = useState<PharmacyTab>('summary')
  const [confirming, setConfirming] = useState(false)
  const [inUse, setInUse] = useState<string | null>(null)

  if (isPending) return <CircularProgress />
  if (error || !pharmacy) return <LoadError error={error} onRetry={refetch} />

  const onDelete = async () => {
    try {
      setInUse(null)
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/farmacias')
      void update()
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      const apiError = toApiError(e)

      // 409 RESOURCE_IN_USE: atiende en exclusiva algún centro o tiene albaranes sin cerrar. El mensaje de la API dice qué hacer.
      if (apiError.code === 'RESOURCE_IN_USE') setInUse(apiError.message)
      else enqueueSnackbar(apiError.message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }

  return (
    <Stack spacing={3}>
      <Stack
        direction={{ xs: 'column', sm: 'row' }}
        justifyContent="space-between"
        alignItems={{ sm: 'center' }}
        spacing={2}
      >
        <Typography variant="h1">{pharmacy.name}</Typography>
        <Stack direction="row" spacing={1}>
          {can('pharmacies.update') && (
            <Button component={Link} href={`/farmacias/${id}/editar`} variant="outlined" startIcon={<EditOutlined />}>
              {es.common.edit}
            </Button>
          )}
          {can('pharmacies.delete') && (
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
      <Tabs
        value={tab}
        onChange={(_, value: PharmacyTab) => setTab(value)}
        variant="scrollable"
        allowScrollButtonsMobile
      >
        <Tab value="summary" label={t.tabs.summary} {...tabProps('pharmacy', 'summary')} />
        {can('users.view') && <Tab value="users" label={t.tabs.users} {...tabProps('pharmacy', 'users')} />}
        {can('centers.view') && <Tab value="centers" label={t.tabs.centers} {...tabProps('pharmacy', 'centers')} />}
        {can('shipments.view') && (
          <Tab value="shipments" label={t.tabs.shipments} {...tabProps('pharmacy', 'shipments')} />
        )}
        <Tab value="documents" label={t.tabs.documents} {...tabProps('pharmacy', 'documents')} />
      </Tabs>
      <TabPanel idPrefix="pharmacy" value="summary" current={tab}>
        <PharmacySummary pharmacy={pharmacy} />
      </TabPanel>
      {can('users.view') && (
        <TabPanel idPrefix="pharmacy" value="users" current={tab}>
          <UsersTable pharmacyId={id} />
        </TabPanel>
      )}
      {can('centers.view') && (
        <TabPanel idPrefix="pharmacy" value="centers" current={tab}>
          <PharmacyCentersTable pharmacyId={id} />
        </TabPanel>
      )}
      {can('shipments.view') && (
        <TabPanel idPrefix="pharmacy" value="shipments" current={tab}>
          <ShipmentsTable fixed={{ pharmacyId: id }} />
        </TabPanel>
      )}
      <TabPanel idPrefix="pharmacy" value="documents" current={tab}>
        <FileList
          endpoint={`/pharmacies/${id}/files`}
          canUpload={can('pharmacies.update')}
          canDelete={can('pharmacies.update')}
        />
      </TabPanel>
      <ConfirmDialog
        open={confirming}
        title={t.deleteTitle}
        message={t.deleteConfirm(pharmacy.name)}
        confirmLabel={es.common.delete}
        color="error"
        loading={remove.isPending}
        onConfirm={() => void onDelete()}
        onClose={() => setConfirming(false)}
      />
    </Stack>
  )
}
