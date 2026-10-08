'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Box, Button, Card, CardContent, CircularProgress, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { ConfirmDialog } from '@/components/feedback/ConfirmDialog'
import { LoadError } from '@/components/feedback/LoadError'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { Role } from '@/lib/api/types'

import { useCreateRole, useDeleteRole, usePermissionCatalog, useUpdateRole } from './api'
import { PermissionMatrix } from './PermissionMatrix'
import { ROLE_FIELDS, roleSchema, type RoleInput } from './schemas'

const t = es.roles

/**
 * Alta (`role` ausente) o edición de un rol. El rol protegido (Titular) se muestra en solo lectura.
 * `onDeleted` avisa a quien carga el rol para que deje de pedirlo antes de navegar.
 */
export function RoleForm({ role, onDeleted }: { role?: Role; onDeleted?: () => void }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session, update } = useSession()
  const catalog = usePermissionCatalog()
  const create = useCreateRole()
  const save = useUpdateRole(role?.id ?? 0)
  const remove = useDeleteRole(role?.id ?? 0)
  const [confirming, setConfirming] = useState(false)
  const readOnly = role?.protected ?? false
  const { register, control, handleSubmit, formState, setError } = useForm<RoleInput>({
    resolver: zodResolver(roleSchema),
    defaultValues: { name: role?.name ?? '', permissions: role?.permissions ?? [] },
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const saved = role ? await save.mutateAsync(values) : await create.mutateAsync(values)
      const myRoles = session?.account?.roles ?? []

      // Si es uno de mis roles, mis permisos han cambiado: se refresca la sesión (menú y botones) sin esperar 5 min.
      if (myRoles.includes(saved.name) || (role !== undefined && myRoles.includes(role.name))) await update()

      enqueueSnackbar(role ? t.updated : t.created, { variant: 'success' })
      router.push('/roles')
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, ROLE_FIELDS)) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  const onDelete = async () => {
    try {
      await remove.mutateAsync()
      onDeleted?.()
      router.push('/roles')
      enqueueSnackbar(t.deleted, { variant: 'success' })
    } catch (error) {
      enqueueSnackbar(toApiError(error).message, { variant: 'error' })
    } finally {
      setConfirming(false)
    }
  }

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {readOnly && <Alert severity="info">{t.protectedNotice}</Alert>}
      <Card>
        <CardContent>
          <TextField
            label={t.name}
            {...register('name')}
            disabled={readOnly}
            error={!!formState.errors.name}
            helperText={formState.errors.name?.message}
            sx={{ maxWidth: 420 }}
          />
        </CardContent>
      </Card>
      <Typography variant="h2">{t.permissions}</Typography>
      {formState.errors.permissions?.message && <Alert severity="error">{formState.errors.permissions.message}</Alert>}
      {catalog.isError ? (
        <LoadError error={catalog.error} onRetry={catalog.refetch} />
      ) : catalog.isPending ? (
        <CircularProgress />
      ) : (
        <Controller
          name="permissions"
          control={control}
          render={({ field }) => (
            <PermissionMatrix
              catalog={catalog.data}
              value={field.value}
              onChange={field.onChange}
              disabled={readOnly}
            />
          )}
        />
      )}
      <Stack direction="row" justifyContent="space-between" spacing={2}>
        <Box>
          {role && !readOnly && (
            <Button color="error" variant="outlined" onClick={() => setConfirming(true)}>
              {es.common.delete}
            </Button>
          )}
        </Box>
        <Stack direction="row" spacing={2}>
          <Button component={Link} href="/roles">
            {readOnly ? es.common.back : es.common.cancel}
          </Button>
          {!readOnly && (
            <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
              {es.common.save}
            </Button>
          )}
        </Stack>
      </Stack>
      {role && (
        <ConfirmDialog
          open={confirming}
          title={t.deleteTitle}
          message={t.deleteConfirm(role.name)}
          confirmLabel={es.common.delete}
          color="error"
          loading={remove.isPending}
          onConfirm={() => void onDelete()}
          onClose={() => setConfirming(false)}
        />
      )}
    </Stack>
  )
}
