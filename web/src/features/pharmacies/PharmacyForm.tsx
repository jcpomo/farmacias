'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import {
  Autocomplete,
  Button,
  Card,
  CardContent,
  FormControlLabel,
  Grid,
  Stack,
  Switch,
  TextField,
  Typography,
} from '@mui/material'
import { useSession } from 'next-auth/react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { PlanLimitNotice } from '@/features/billing/PlanLimitNotice'
import { es } from '@/i18n/es'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { fieldError } from '@/lib/forms/fields'

import { useCreatePharmacy, useUpdatePharmacy } from './api'
import { PHARMACY_FIELDS, pharmacySchema, toPharmacyPayload, type PharmacyInput } from './schemas'
import { PHARMACY_SECTIONS } from './sections'

const t = es.pharmacies

type Props = { defaultValues: PharmacyInput; pharmacyId?: number }

export function PharmacyForm({ defaultValues, pharmacyId }: Props) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const { update } = useSession()
  const create = useCreatePharmacy()
  const save = useUpdatePharmacy(pharmacyId ?? 0)
  const [limitReached, setLimitReached] = useState(false)
  const { register, control, handleSubmit, formState, setError } = useForm<PharmacyInput>({
    resolver: zodResolver(pharmacySchema),
    defaultValues,
  })
  const editing = pharmacyId !== undefined

  const onSubmit = handleSubmit(async values => {
    setLimitReached(false)

    try {
      const payload = toPharmacyPayload(values)
      const pharmacy = editing ? await save.mutateAsync(payload) : await create.mutateAsync(payload)
      // La sesión guarda las farmacias del usuario (inicio, formulario de usuarios): se refresca.
      void update()
      enqueueSnackbar(editing ? t.updated : t.created, { variant: 'success' })
      router.push(`/farmacias/${pharmacy.id}`)
    } catch (error) {
      const apiError = toApiError(error)

      if (apiError.code === 'PLAN_LIMIT_REACHED') setLimitReached(true)
      else {
        const applied = applyFieldErrors(apiError, setError, PHARMACY_FIELDS)
        // Errores por elemento (`pharmacy_systems.0`) no tienen campo propio: se avisa con el mensaje general.
        const unmapped = Object.keys(apiError.fieldErrors).some(key => key.startsWith('pharmacy_systems.'))

        if (!applied || unmapped) enqueueSnackbar(apiError.message, { variant: 'error' })
      }
    }
  })

  // El error puede ser de la lista (`max(20)`) o de un elemento (`pharmacy_systems.N`): se muestra el primero.
  const systemsError =
    fieldError(formState.errors, 'pharmacy_systems') ??
    Object.keys(formState.errors.pharmacy_systems ?? {})
      .map(index => fieldError(formState.errors, `pharmacy_systems.${index}`))
      .find(message => message !== undefined)

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {limitReached && <PlanLimitNotice resource="pharmacies" />}
      {PHARMACY_SECTIONS.map(section => (
        <Card key={section.title}>
          <CardContent>
            <Typography variant="h3" mb={2}>
              {section.title}
            </Typography>
            <Grid container spacing={2}>
              {section.switches?.map(name => (
                <Grid key={name} size={{ xs: 12, md: 6 }}>
                  <Controller
                    name={name}
                    control={control}
                    render={({ field }) => (
                      <FormControlLabel
                        label={t.fields[name]}
                        control={
                          <Switch
                            checked={field.value}
                            onChange={(_, checked) => field.onChange(checked)}
                            onBlur={field.onBlur}
                            inputRef={field.ref}
                          />
                        }
                      />
                    )}
                  />
                </Grid>
              ))}
              {section.fields.map(def => {
                const message = fieldError(formState.errors, def.name)

                return (
                  <Grid key={def.name} size={{ xs: 12, md: def.md }}>
                    <TextField
                      label={t.fields[def.name]}
                      type={def.type}
                      slotProps={{ htmlInput: def.inputMode ? { inputMode: def.inputMode } : undefined }}
                      {...register(def.name)}
                      error={!!message}
                      helperText={message}
                    />
                  </Grid>
                )
              })}
              {section.systems && (
                <Grid size={{ xs: 12 }}>
                  <Controller
                    name="pharmacy_systems"
                    control={control}
                    render={({ field }) => (
                      <Autocomplete
                        multiple
                        freeSolo
                        options={[]}
                        value={field.value}
                        onChange={(_, value) => field.onChange(value.map(item => item.trim()).filter(Boolean))}
                        onBlur={field.onBlur}
                        renderInput={params => (
                          <TextField
                            {...params}
                            label={t.fields.pharmacy_systems}
                            error={!!systemsError}
                            helperText={systemsError ?? t.systemsHelp}
                          />
                        )}
                      />
                    )}
                  />
                </Grid>
              )}
            </Grid>
          </CardContent>
        </Card>
      ))}
      <Stack direction="row" justifyContent="flex-end" spacing={2}>
        <Button component={Link} href={editing ? `/farmacias/${pharmacyId}` : '/farmacias'}>
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
          {es.common.save}
        </Button>
      </Stack>
    </Stack>
  )
}
