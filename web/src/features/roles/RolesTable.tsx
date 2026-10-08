'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import LockOutlined from '@mui/icons-material/LockOutlined'
import {
  Button,
  Card,
  CircularProgress,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableRow,
  Typography,
} from '@mui/material'
import Link from 'next/link'

import { LinkCell } from '@/components/data/LinkCell'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'

import { useRoles } from './api'

const t = es.roles

/** Los roles de una cuenta son pocos y la API los devuelve sin paginar (Titular primero): tabla simple en lugar de DataGrid. */
export function RolesTable() {
  const roles = useRoles()

  return (
    <Stack spacing={2}>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" spacing={2}>
        <Typography variant="h1">{t.title}</Typography>
        <Button component={Link} href="/roles/nuevo" variant="contained" startIcon={<AddOutlined />}>
          {t.new}
        </Button>
      </Stack>
      {roles.isError ? (
        <LoadError error={roles.error} onRetry={roles.refetch} />
      ) : roles.isPending ? (
        <CircularProgress />
      ) : (
        <Card>
          <Table aria-label={t.title}>
            <TableHead>
              <TableRow>
                <TableCell>{t.name}</TableCell>
                <TableCell align="right">{t.usersCount}</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {roles.data.map(role => (
                <TableRow key={role.id} hover>
                  <TableCell>
                    <Stack direction="row" spacing={1} alignItems="center">
                      <LinkCell href={`/roles/${role.id}`}>{role.name}</LinkCell>
                      {role.protected && <LockOutlined fontSize="small" color="action" titleAccess={t.protected} />}
                    </Stack>
                  </TableCell>
                  <TableCell align="right">{role.users_count}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </Card>
      )}
    </Stack>
  )
}
