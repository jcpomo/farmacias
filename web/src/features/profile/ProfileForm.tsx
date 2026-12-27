'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button, Card, CardContent, Grid, Stack, TextField, Typography } from '@mui/material'
import { useSession } from 'next-auth/react'
import { useSnackbar } from 'notistack'
import { useForm } from 'react-hook-form'

import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import type { TenantUser } from '@/lib/api/types'

import { useUpdateProfile } from './api'
import { PROFILE_FIELDS, profileSchema, profileToForm, toProfilePayload, type ProfileInput } from './schemas'

const f = es.users.fields

// Los datos del perfil son los de quien escribe: aquí sí se permite el autocompletado, con cada campo identificado.
const FIELDS: { name: keyof ProfileInput; md: number; autoComplete: string }[] = [
  { name: 'name', md: 6, autoComplete: 'given-name' },
  { name: 'last_name', md: 6, autoComplete: 'family-name' },
  { name: 'dni', md: 3, autoComplete: 'off' },
  { name: 'phone', md: 3, autoComplete: 'tel' },
  { name: 'address', md: 12, autoComplete: 'street-address' },
  { name: 'city', md: 5, autoComplete: 'address-level2' },
  { name: 'province', md: 5, autoComplete: 'address-level1' },
  { name: 'zip_code', md: 2, autoComplete: 'postal-code' },
]

export function ProfileForm({ user }: { user: TenantUser }) {
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const save = useUpdateProfile()
  const { register, handleSubmit, formState, setError, reset } = useForm<ProfileInput>({
    resolver: zodResolver(profileSchema),
    defaultValues: profileToForm(user),
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const saved = await save.mutateAsync(toProfilePayload(values))
      reset(profileToForm(saved))
      // El nombre del menú de usuario sale de la sesión.
      void update()
      enqueueSnackbar(es.profile.saved, { variant: 'success' })
    } catch (error) {
      const apiError = toApiError(error)

      if (!applyFieldErrors(apiError, setError, PROFILE_FIELDS)) enqueueSnackbar(apiError.message, { variant: 'error' })
    }
  })

  return (
    <Card component="form" onSubmit={onSubmit} noValidate>
      <CardContent>
        <Typography variant="h3" mb={2}>
          {es.profile.data}
        </Typography>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextField label={f.email} value={user.email} disabled helperText={es.profile.emailLocked} />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }} />
          {FIELDS.map(field => (
            <Grid key={field.name} size={{ xs: 12, md: field.md }}>
              <TextField
                label={f[field.name]}
                autoComplete={field.autoComplete}
                {...register(field.name)}
                error={!!formState.errors[field.name]}
                helperText={formState.errors[field.name]?.message}
              />
            </Grid>
          ))}
        </Grid>
        <Stack direction="row" justifyContent="flex-end" mt={2}>
          <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
            {es.common.save}
          </Button>
        </Stack>
      </CardContent>
    </Card>
  )
}
