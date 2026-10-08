'use client'

import DeleteOutline from '@mui/icons-material/DeleteOutline'
import EditOutlined from '@mui/icons-material/EditOutlined'
import { Button, CircularProgress, Stack, Tab, Tabs, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState, type ReactNode } from 'react'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { FileList } from '@/features/files/FileList'
import { UsersTable } from '@/features/users/UsersTable'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useDeletePharmacy, usePharmacy } from './api'
import { PharmacySummary } from './PharmacySummary'

const t = es.pharmacies

type PharmacyTab = 'summary' | 'users' | 'documents'

const tabProps = (value: PharmacyTab) => ({
  id: `pharmacy-tab-${value}`,
  'aria-controls': `pharmacy-tabpanel-${value}`,
})

/** Todos los paneles existen (para que `aria-controls` apunte a algo), pero solo el activo monta su contenido. */
function TabPanel({ value, current, children }: { value: PharmacyTab; current: PharmacyTab; children: ReactNode }) {
  return (
    <div
      role="tabpanel"
      id={`pharmacy-tabpanel-${value}`}
      aria-labelledby={`pharmacy-tab-${value}`}
      hidden={value !== current}
    >
      {value === current && children}
    </div>
  )
}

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

  if (isPending) return <CircularProgress />
  if (error || !pharmacy) return <LoadError error={error} onRetry={refetch} />

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      setDeleted(true)
      router.push('/farmacias')
      void update()
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (e) {
      enqueueSnackbar(toApiError(e).message, { variant: 'error' })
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
      <Tabs
        value={tab}
        onChange={(_, value: PharmacyTab) => setTab(value)}
        variant="scrollable"
        allowScrollButtonsMobile
      >
        <Tab value="summary" label={t.tabs.summary} {...tabProps('summary')} />
        {can('users.view') && <Tab value="users" label={t.tabs.users} {...tabProps('users')} />}
        <Tab value="documents" label={t.tabs.documents} {...tabProps('documents')} />
      </Tabs>
      <TabPanel value="summary" current={tab}>
        <PharmacySummary pharmacy={pharmacy} />
      </TabPanel>
      {can('users.view') && (
        <TabPanel value="users" current={tab}>
          <UsersTable pharmacyId={id} />
        </TabPanel>
      )}
      <TabPanel value="documents" current={tab}>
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
