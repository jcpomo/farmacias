'use client'

import { FormHelperText, Grid } from '@mui/material'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import { MAX_PLANTAS, optionLabel, plantasFor } from '../options'
import { plantasCount, type CenterForm } from '../schemas/form'
import { visible } from '../schemas/visibility'

import { CenterSwitch, CenterTextField, OptionCheckboxes, SectionTitle, useCenterValues } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 3 — Camas y Comedores (reglas 2 y 3). */
export function Step3Fields({ options }: StepFieldsProps) {
  const { getValues, setValue, formState } = useFormContext<CenterForm>()
  const values = useCenterValues()
  const count = plantasCount(values)

  // Al cambiar el número de plantas (anexo, paso 3): las camas se ajustan conservando las de las plantas que siguen,
  // y las plantas que dejan de existir salen de los comedores y de la ubicación de la farmacia (paso 6).
  useEffect(() => {
    if (count === null) return

    const plantas = plantasFor(count)
    const camas = getValues('camas_por_planta')

    if (Object.keys(camas).length === plantas.length && plantas.every(planta => planta in camas)) return

    setValue('camas_por_planta', Object.fromEntries(plantas.map(planta => [planta, camas[planta] ?? ''])), {
      shouldDirty: true,
    })
    setValue(
      'ubicacion_comedores',
      getValues('ubicacion_comedores').filter(planta => plantas.includes(planta)),
      { shouldDirty: true }
    )
    setValue(
      'ubicacion_farmacia',
      getValues('ubicacion_farmacia').filter(planta => plantas.includes(planta)),
      { shouldDirty: true }
    )
  }, [count, getValues, setValue])

  // Se pintan las plantas que hay en `camas_por_planta`: mientras el número escrito no es válido, las últimas buenas.
  const plantas = plantasFor(MAX_PLANTAS).filter(planta => planta in values.camas_por_planta)
  const plantaOptions = options.plantas.filter(option => plantas.includes(option.value))
  const camasError = fieldError(formState.errors, 'camas_por_planta')
  // Con «Solo planta baja» el número de plantas está oculto, pero la API puede rechazarlo al editar el paso.
  const plantasError = values.solo_planta_baja ? fieldError(formState.errors, 'numero_plantas') : undefined

  return (
    <Grid container spacing={2}>
      <Grid size={12}>
        <CenterSwitch
          name="solo_planta_baja"
          label={f.solo_planta_baja}
          helperText={es.centers.help.solo_planta_baja}
        />
        {plantasError && <FormHelperText error>{plantasError}</FormHelperText>}
      </Grid>
      {!values.solo_planta_baja && (
        <Grid size={{ xs: 12, md: 6 }}>
          <CenterTextField
            name="numero_plantas"
            label={f.numero_plantas}
            helperText={es.centers.help.numero_plantas}
            numeric
            required
          />
        </Grid>
      )}
      <Grid size={12}>
        <SectionTitle>{f.camasGroup}</SectionTitle>
        {camasError && <FormHelperText error>{camasError}</FormHelperText>}
      </Grid>
      {plantas.map(planta => (
        <Grid key={planta} size={{ xs: 12, sm: 6, md: 3 }}>
          <CenterTextField
            name={`camas_por_planta.${planta}`}
            label={f.camas(optionLabel(options, 'plantas', planta))}
            numeric
            required
          />
        </Grid>
      ))}
      <Grid size={{ xs: 12, md: 6 }}>
        <CenterTextField name="numero_comedores" label={f.numero_comedores} numeric required />
      </Grid>
      {visible.ubicacion_comedores(values) && (
        <Grid size={12}>
          <OptionCheckboxes name="ubicacion_comedores" label={f.ubicacion_comedores} options={plantaOptions} required />
        </Grid>
      )}
    </Grid>
  )
}
