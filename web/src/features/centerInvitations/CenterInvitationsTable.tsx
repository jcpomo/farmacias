'use client'

import ArrowBackOutlined from '@mui/icons-material/ArrowBackOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import Link from 'next/link'
import { useSnackbar } from 'notistack'
import { useState } from 'react'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip, type ChipColor } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import type { CenterInvitation, CenterInvitationStatus, CenterInvitationWithUrl } from '@/lib/api/types'
import { formatDate } from '@/lib/format'

import {
  useCenterInvitations,
  useResendCenterInvitation,
  useRevokeCenterInvitation,
  type CenterInvitationFilters,
} from './api'
import { InvitationLinkDialog } from './InvitationLink'
import { InviteCenterButton } from './InviteCenterButton'

const t = es.centerInvitations

const STATUS_COLORS: Record<CenterInvitationStatus, ChipColor> = {
  pending: 'info',
  used: 'success',
  expired: 'warning',
  revoked: 'default',
}

const STATUS_OPTIONS = (['pending', 'used', 'expired', 'revoked'] as const).map(value => ({
  value,
  label: t.status[value],
}))

/** Revocar y reenviar solo tienen sentido mientras el centro no ha enviado su ficha. */
const isOpen = (status: CenterInvitationStatus) => status === 'pending' || status === 'expired'

export function CenterInvitationsTable() {
  const { enqueueSnackbar } = useSnackbar()
  const list = useServerList<CenterInvitationFilters>({ filters: { status: '' } })
  const query = useCenterInvitations(list.params)
  const revoke = useRevokeCenterInvitation()
  const resend = useResendCenterInvitation()
  const [toRevoke, setToRevoke] = useState<CenterInvitation | null>(null)
  const [link, setLink] = useState<CenterInvitationWithUrl | null>(null)

  const confirmRevoke = async () => {
    if (!toRevoke) return

    try {
      await revoke.mutateAsync(toRevoke.id)
      enqueueSnackbar(t.revoked, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setToRevoke(null)
    }
  }

  const runResend = async (invitation: CenterInvitation) => {
    try {
      setLink(await resend.mutateAsync(invitation.id))
    } catch (error) {
      const apiError = toApiError(error)
      enqueueSnackbar(apiError.status === 429 ? t.tooMany : apiError.message, { variant: 'error' })
    }
  }

  const columns: GridColDef<CenterInvitation>[] = [
    {
      field: 'status',
      headerName: t.fields.status,
      width: 130,
      sortable: false,
      renderCell: ({ row }) => <StatusChip label={t.status[row.status]} color={STATUS_COLORS[row.status]} />,
    },
    {
      field: 'pharmacies',
      headerName: t.fields.pharmacies,
      flex: 1,
      minWidth: 180,
      sortable: false,
      valueGetter: (_value, row) => row.pharmacies.map(pharmacy => pharmacy.name).join(', '),
    },
    {
      field: 'email',
      headerName: t.fields.email,
      flex: 1,
      minWidth: 180,
      sortable: false,
      valueFormatter: (value: string | null) => value ?? t.noEmail,
    },
    {
      field: 'center',
      headerName: t.fields.center,
      flex: 1,
      minWidth: 180,
      sortable: false,
      renderCell: ({ row }) =>
        row.center ? (
          <LinkCell href={`/centros/${row.center.id}`}>{row.center.nombre_centro}</LinkCell>
        ) : (
          es.common.empty
        ),
    },
    {
      field: 'expires_at',
      headerName: t.fields.expiresAt,
      width: 130,
      valueFormatter: (value: string) => formatDate(value),
    },
    {
      field: 'created_at',
      headerName: t.fields.createdAt,
      width: 130,
      valueFormatter: (value: string) => formatDate(value),
    },
    {
      field: 'actions',
      headerName: es.common.actions,
      width: 210,
      sortable: false,
      renderCell: ({ row }) =>
        isOpen(row.status) ? (
          <Stack direction="row" spacing={1} alignItems="center" height="100%">
            <Button size="small" onClick={() => void runResend(row)} disabled={resend.isPending}>
              {t.resend}
            </Button>
            <Button size="small" color="error" onClick={() => setToRevoke(row)}>
              {t.revoke}
            </Button>
          </Stack>
        ) : null,
    },
  ]

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Stack spacing={0.5} alignItems="flex-start">
          <Button component={Link} href="/centros" startIcon={<ArrowBackOutlined />}>
            {t.backToCenters}
          </Button>
          <Typography variant="h1">{t.title}</Typography>
        </Stack>
        <InviteCenterButton />
      </Stack>
      <DataTable
        label={t.title}
        list={list}
        query={query}
        columns={columns}
        searchable={false}
        toolbar={
          <FilterSelect
            label={t.fields.status}
            value={list.filters.status}
            options={STATUS_OPTIONS}
            onChange={value => list.setFilter('status', value)}
          />
        }
      />
      <ConfirmDialog
        open={toRevoke !== null}
        title={t.revokeTitle}
        message={t.revokeConfirm}
        confirmLabel={t.revoke}
        color="error"
        loading={revoke.isPending}
        onConfirm={() => void confirmRevoke()}
        onClose={() => setToRevoke(null)}
      />
      <InvitationLinkDialog invitation={link} onClose={() => setLink(null)} />
    </Stack>
  )
}
