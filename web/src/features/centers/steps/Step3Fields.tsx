'use client'

import { FormHelperText, Grid } from '@mui/material'
import { useId, useState } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import { optionLabel, plantasFor } from '../options'
import { plantasCount, type CenterForm } from '../schemas/form'
import { visible } from '../schemas/visibility'

import { CenterSwitch, CenterTextField, OptionCheckboxes, SectionTitle, useCenterValues } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 3 — Camas y Comedores (reglas 2 y 3). */
export function Step3Fields({ options }: StepFieldsProps) {
  const { formState } = useFormContext<CenterForm>()
  const values = useCenterValues()
  const count = plantasCount(values)

  // Al bajar el número de plantas no se borra nada: las camas y las plantas elegidas de las que ya no existen se
  // conservan por si se vuelve a subir (el esquema y el envío las ignoran). Las camas nuevas se crean al montar su campo.
  // Se pintan las plantas del último número válido: mientras el número escrito no lo es, las últimas buenas.
  const [lastCount, setLastCount] = useState(count ?? 0)
  if (count !== null && count !== lastCount) setLastCount(count)
  const plantas = plantasFor(count ?? lastCount)
  const plantaOptions = options.plantas.filter(option => plantas.includes(option.value))
  const camasTitleId = useId()
  const camasErrorId = useId()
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
          error={plantasError}
        />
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
      <Grid
        size={12}
        role="group"
        aria-labelledby={camasTitleId}
        aria-describedby={camasError ? camasErrorId : undefined}
      >
        <Grid container spacing={2}>
          <Grid size={12}>
            <SectionTitle id={camasTitleId}>{f.camasGroup}</SectionTitle>
            {camasError && (
              <FormHelperText id={camasErrorId} error>
                {camasError}
              </FormHelperText>
            )}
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
        </Grid>
      </Grid>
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
