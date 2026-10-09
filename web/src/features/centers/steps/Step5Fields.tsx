'use client'

import { Grid, Stack } from '@mui/material'

import { es } from '@/i18n/es'

import { visible } from '../schemas/visibility'

import { CenterTextField, ChoiceRadios, OptionCheckboxes, SectionTitle, useCenterValues, YesNoRadios } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 5 — Atención Médica y Prestación Farmacéutica (regla 8; los días con horario son las claves de `horario`). */
export function Step5Fields({ options }: StepFieldsProps) {
  const values = useCenterValues()
  const days = options.dias_semana.filter(day => values.horario_dias.includes(day.value))

  return (
    <Stack spacing={3}>
      <OptionCheckboxes name="horario_dias" label={f.horario} options={options.dias_semana} required />
      {days.map(day => (
        <Stack key={day.value} spacing={1}>
          <SectionTitle>{f.horarioDia(day.label)}</SectionTitle>
          <Grid container spacing={2}>
            <Grid size={{ xs: 6, md: 3 }}>
              <CenterTextField name={`horario.${day.value}.inicio`} label={f.inicio(day.label)} type="time" required />
            </Grid>
            <Grid size={{ xs: 6, md: 3 }}>
              <CenterTextField name={`horario.${day.value}.fin`} label={f.fin(day.label)} type="time" required />
            </Grid>
          </Grid>
        </Stack>
      ))}
      <YesNoRadios name="sistema_informatico_recetas" label={f.sistema_informatico_recetas} />
      <YesNoRadios name="recetas_centro_salud" label={f.recetas_centro_salud} />
      {visible.nombre_centro_salud(values) && (
        <CenterTextField name="nombre_centro_salud" label={f.nombre_centro_salud} required />
      )}
      <ChoiceRadios
        name="nivel_coordinacion"
        label={f.nivel_coordinacion}
        options={options.niveles_coordinacion}
        required
        row
      />
    </Stack>
  )
}
