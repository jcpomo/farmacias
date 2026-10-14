'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import { Button, Stack, Typography } from '@mui/material'
import type { GridColDef } from '@mui/x-data-grid'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'

import { DataTable } from '@/components/data/DataTable'
import { FilterSelect } from '@/components/data/FilterSelect'
import { LinkCell } from '@/components/data/LinkCell'
import { StatusChip } from '@/components/data/StatusChip'
import { useServerList } from '@/components/data/useServerList'
import { useRoles } from '@/features/roles/api'
import { es } from '@/i18n/es'
import type { TenantUser } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'
import { formatDate, formatDateTime, fullName } from '@/lib/format'

import { EMPTY_USER_FILTERS, useUsers, type UserFilters } from './api'

const t = es.users

const ACTIVE_OPTIONS = [
  { value: 'true', label: t.activeFilter.active },
  { value: 'false', label: t.activeFilter.inactive },
] as const

const columns: GridColDef<TenantUser>[] = [
  {
    field: 'name',
    headerName: t.fields.name,
    flex: 1.3,
    minWidth: 180,
    renderCell: ({ row }) => <LinkCell href={`/usuarios/${row.id}`}>{fullName(row)}</LinkCell>,
  },
  { field: 'email', headerName: t.fields.email, flex: 1.2, minWidth: 200 },
  {
    field: 'role',
    headerName: t.fields.role,
    width: 150,
    sortable: false,
    valueFormatter: (value: string | null) => value ?? t.noRole,
  },
  {
    field: 'pharmacies',
    headerName: t.fields.pharmacies,
    flex: 1,
    minWidth: 160,
    sortable: false,
    valueGetter: (_value, row) => row.pharmacies.map(pharmacy => pharmacy.name).join(', '),
  },
  {
    field: 'active',
    headerName: es.common.status,
    width: 130,
    sortable: false,
    renderCell: ({ row }) => (
      <StatusChip label={row.active ? t.active : t.inactive} color={row.active ? 'success' : 'default'} />
    ),
  },
  {
    field: 'last_login_at',
    headerName: t.lastLogin,
    width: 160,
    valueFormatter: (value: string | null) => (value ? formatDateTime(value) : t.neverLoggedIn),
  },
  {
    field: 'created_at',
    headerName: es.common.createdAt,
    width: 130,
    valueFormatter: (value: string) => formatDate(value),
  },
]

/**
 * Listado de usuarios. Con `pharmacyId` es la pestaña «Usuarios» de una farmacia: sin título ni filtro de farmacia.
 * `initialFilters` llega de la URL (enlace «Usuarios activos» del panel, spec 6C §5.1).
 */
export function UsersTable({
  pharmacyId,
  initialFilters,
}: {
  pharmacyId?: number
  initialFilters?: Partial<UserFilters>
}) {
  const router = useRouter()
  const { data: session } = useSession()
  const { can } = usePermissions()
  const embedded = pharmacyId !== undefined
  const list = useServerList<UserFilters>({
    filters: { ...EMPTY_USER_FILTERS, ...initialFilters, ...(embedded ? { pharmacy: String(pharmacyId) } : {}) },
  })
  const query = useUsers(list.params)
  // GET /roles solo se permite con roles.manage, users.create o users.update (spec §3.3).
  const roles = useRoles({ enabled: can(['roles.manage', 'users.create', 'users.update']) })
  const roleOptions = (roles.data ?? []).map(role => ({ value: role.name, label: role.name }))
  const pharmacyOptions = (session?.account?.pharmacies ?? []).map(pharmacy => ({
    value: String(pharmacy.id),
    label: pharmacy.name,
  }))

  const table = (
    <DataTable
      label={t.title}
      list={list}
      query={query}
      columns={columns}
      onRowClick={row => router.push(`/usuarios/${row.id}`)}
      toolbar={
        <>
          {roleOptions.length > 0 && (
            <FilterSelect
              label={t.fields.role}
              value={list.filters.role}
              options={roleOptions}
              onChange={value => list.setFilter('role', value)}
            />
          )}
          {!embedded && (
            <FilterSelect
              label={t.filterPharmacy}
              value={list.filters.pharmacy}
              options={pharmacyOptions}
              onChange={value => list.setFilter('pharmacy', value)}
            />
          )}
          <FilterSelect
            label={es.common.status}
            value={list.filters.active}
            options={ACTIVE_OPTIONS}
            onChange={value => list.setFilter('active', value)}
          />
        </>
      }
    />
  )

  if (embedded) return table

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        {can('users.create') && (
          <Button component={Link} href="/usuarios/nuevo" variant="contained" startIcon={<AddOutlined />}>
            {t.new}
          </Button>
        )}
      </Stack>
      {table}
    </Stack>
  )
}
