'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Card, CardContent, Grid, MenuItem, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useMemo, useState } from 'react'
import { Controller, useForm, useWatch } from 'react-hook-form'

import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { useCenterChoices } from '@/features/centers/api'
import { useRoles } from '@/features/roles/api'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { TenantUser } from '@/lib/api/types'
import { usePermissions } from '@/lib/auth/usePermissions'

import { useCreateUser, useUpdateUser } from './api'
import { AssignedCentersField, centerErrorMessage } from './AssignedCentersField'
import { inactiveUserFrom, type InactiveUser } from './inactive'
import { ReactivateDialog } from './ReactivateDialog'
import {
  buildUserSchema,
  emptyUser,
  toUserPayload,
  USER_FIELDS,
  userToForm,
  type UserInput,
  type UserTextField,
} from './schemas'

const t = es.users

const TEXT_FIELDS: { name: UserTextField; md: number; type?: 'email' }[] = [
  { name: 'name', md: 6 },
  { name: 'last_name', md: 6 },
  { name: 'email', md: 6, type: 'email' },
  { name: 'dni', md: 3 },
  { name: 'phone', md: 3 },
  { name: 'address', md: 12 },
  { name: 'city', md: 5 },
  { name: 'province', md: 5 },
  { name: 'zip_code', md: 2 },
]

/** Alta (`user` ausente) o edición de un usuario. */
export function UserForm({ user }: { user?: TenantUser }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { data: session, update } = useSession()
  const { can } = usePermissions()
  const roles = useRoles()
  const create = useCreateUser()
  const save = useUpdateUser(user?.id ?? 0)
  const [inactive, setInactive] = useState<InactiveUser | null>(null)
  const [limitReached, setLimitReached] = useState(false)

  const account = session?.account
  const requirePharmacy = !can('pharmacies.access_all')
  const schema = useMemo(() => buildUserSchema({ requirePharmacy }), [requirePharmacy])
  const isSelf = user !== undefined && user.id === account?.user.id

  const { register, control, handleSubmit, formState, setError } = useForm<UserInput>({
    resolver: zodResolver(schema),
    defaultValues: user ? userToForm(user) : emptyUser,
  })

  // El campo «Centros asignados» solo tiene sentido si el rol elegido limita a centros asignados (técnicos).
  const roleName = useWatch({ control, name: 'role' })
  const restrictsCenters =
    can('centers.view') && (roles.data ?? []).some(role => role.name === roleName && role.centers_assigned_only)
  // Opciones del campo y nombres de los centros para los errores `center_ids.N`.
  const centerChoices = useCenterChoices(restrictsCenters)

  // Solo los roles que la API deja asignar (rol Titular y techo de privilegios, spec §3.2); el rol actual del usuario
  // editado se deja visible aunque no sea asignable, para que el campo muestre su valor.
  const roleOptions = (roles.data ?? []).filter(role => role.assignable || role.name === user?.role)
  // Las farmacias asignables son las de la sesión (todas con access_all; si no, las propias). La API solo devuelve
  // las del usuario que ve quien consulta y conserva las demás al guardar; si la sesión está desfasada y llega una
  // que no está en ella, se muestra desactivada y se reenvía (la API acepta las que el usuario ya tenía).
  const own = account?.pharmacies ?? []
  const ownIds = new Set(own.map(pharmacy => pharmacy.id))
  const pharmacyOptions = [
    ...own.map(pharmacy => ({ ...pharmacy, foreign: false })),
    ...(user?.pharmacies ?? [])
      .filter(pharmacy => !ownIds.has(pharmacy.id))
      .map(pharmacy => ({ ...pharmacy, foreign: true })),
  ]
  const pharmacyName = (id: number) => pharmacyOptions.find(pharmacy => pharmacy.id === id)?.name ?? es.common.idRef(id)

  const onSubmit = handleSubmit(async values => {
    setLimitReached(false)

    try {
      const payload = toUserPayload(values, { includeCenters: restrictsCenters })
      const saved = user ? await save.mutateAsync(payload) : await create.mutateAsync(payload)
      if (isSelf) void update()
      enqueueSnackbar(user ? t.updated : t.created, { variant: 'success' })
      router.push(`/usuarios/${saved.id}`)
    } catch (error) {
      const apiError = toApiError(error)
      const existing = inactiveUserFrom(apiError)

      if (existing) setInactive(existing)
      else if (apiError.code === 'PLAN_LIMIT_REACHED') setLimitReached(true)
      else {
        const applied = applyFieldErrors(apiError, setError, USER_FIELDS)
        // Errores por centro (`center_ids.N`, todos a la vez; «Ninguna farmacia de … atiende este centro.» nombra al
        // técnico): se pintan juntos en el campo, cada uno con el nombre de su centro delante.
        const centerMessage = centerErrorMessage(apiError, values.center_ids, [
          ...(centerChoices.data ?? []),
          ...(user?.centers ?? []),
        ])

        if (centerMessage) setError('center_ids', { type: 'server', message: centerMessage })
        if (!applied && !centerMessage) enqueueSnackbar(apiError.message, { variant: 'error' })
      }
    }
  })

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {limitReached && <PlanLimitNotice resource="users" />}
      <Card>
        <CardContent>
          <Typography variant="h3" mb={2}>
            {t.sections.personal}
          </Typography>
          <Grid container spacing={2}>
            {TEXT_FIELDS.map(field => (
              <Grid key={field.name} size={{ xs: 12, md: field.md }}>
                <TextField
                  label={t.fields[field.name]}
                  type={field.type}
                  {...register(field.name)}
                  error={!!formState.errors[field.name]}
                  helperText={
                    formState.errors[field.name]?.message ?? (field.name === 'email' && !user ? t.emailHelp : undefined)
                  }
                />
              </Grid>
            ))}
          </Grid>
        </CardContent>
      </Card>
      <Card>
        <CardContent>
          <Typography variant="h3" mb={2}>
            {t.sections.access}
          </Typography>
          <Grid container spacing={2}>
            <Grid size={{ xs: 12, md: 6 }}>
              <Controller
                name="role"
                control={control}
                render={({ field, fieldState }) => (
                  <TextField
                    select
                    label={t.fields.role}
                    value={field.value}
                    onChange={field.onChange}
                    onBlur={field.onBlur}
                    inputRef={field.ref}
                    disabled={isSelf}
                    error={!!fieldState.error}
                    helperText={fieldState.error?.message ?? (isSelf ? t.ownRoleLocked : undefined)}
                  >
                    {roleOptions.map(role => (
                      <MenuItem key={role.id} value={role.name}>
                        {role.name}
                      </MenuItem>
                    ))}
                  </TextField>
                )}
              />
            </Grid>
            <Grid size={{ xs: 12, md: 6 }}>
              <Controller
                name="pharmacy_ids"
                control={control}
                render={({ field, fieldState }) => (
                  <TextField
                    select
                    label={t.fields.pharmacies}
                    value={field.value}
                    onChange={event => {
                      const value: unknown = event.target.value
                      field.onChange(
                        Array.isArray(value) ? value.map(Number) : String(value).split(',').filter(Boolean).map(Number)
                      )
                    }}
                    onBlur={field.onBlur}
                    inputRef={field.ref}
                    error={!!fieldState.error}
                    helperText={fieldState.error?.message}
                    slotProps={{
                      select: {
                        multiple: true,
                        renderValue: selected => (selected as number[]).map(pharmacyName).join(', '),
                      },
                    }}
                  >
                    {pharmacyOptions.map(pharmacy => (
                      <MenuItem key={pharmacy.id} value={pharmacy.id} disabled={pharmacy.foreign}>
                        {pharmacy.foreign ? `${pharmacy.name} (${t.foreignPharmacy})` : pharmacy.name}
                      </MenuItem>
                    ))}
                  </TextField>
                )}
              />
            </Grid>
            {restrictsCenters && (
              <Grid size={{ xs: 12 }}>
                <AssignedCentersField
                  control={control}
                  current={user?.centers ?? []}
                  choices={centerChoices.data ?? []}
                  loading={centerChoices.isPending}
                />
              </Grid>
            )}
          </Grid>
        </CardContent>
      </Card>
      <Stack direction="row" justifyContent="flex-end" spacing={2}>
        <Button component={Link} href={user ? `/usuarios/${user.id}` : '/usuarios'}>
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
          {es.common.save}
        </Button>
      </Stack>
      <ReactivateDialog user={inactive} onClose={() => setInactive(null)} />
    </Stack>
  )
}
