'use client'

import { Grid, Stack } from '@mui/material'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import { PROFESSIONS } from '../options'
import type { CenterForm } from '../schemas/form'
import { visible } from '../schemas/visibility'

import { CenterTextField, ChoiceRadios, OptionCheckboxes, SectionTitle, useCenterValues } from './controls'
import { ProfessionRows } from './ProfessionRows'
import type { StepFieldsProps } from './types'

const f = es.centers.fields
const CONTACTS = ['director', 'supervisor'] as const

/** Paso 4 — Recursos Humanos y Equipo Interdisciplinar (reglas 4 a 7). */
export function Step4Fields({ options }: StepFieldsProps) {
  const { getValues, setValue } = useFormContext<CenterForm>()
  const values = useCenterValues()
  const checked = PROFESSIONS.filter(profession => visible.profession(values, profession.slug)).map(
    profession => profession.slug
  )

  // Desmarcar una profesión descarta sus filas y su cantidad.
  useEffect(() => {
    for (const profession of PROFESSIONS) {
      if (checked.includes(profession.slug)) continue

      if (getValues(profession.rows).length > 0) setValue(profession.rows, [], { shouldDirty: true })
      if (getValues(profession.count) !== '') setValue(profession.count, '', { shouldDirty: true })
    }
  }, [checked.join(','), getValues, setValue]) // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <Stack spacing={3}>
      <SectionTitle>{es.centers.sections.figuraProfesional}</SectionTitle>
      {CONTACTS.map(who => (
        <Grid container spacing={2} key={who}>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField name={`${who}.nombre`} label={f[who].nombre} required />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${who}.telefono`}
              label={f.contactSummary(f[who].telefono, f[who].title)}
              type="tel"
              required
            />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${who}.email`}
              label={f.contactSummary(f[who].email, f[who].title)}
              type="email"
              required
            />
          </Grid>
        </Grid>
      ))}
      <OptionCheckboxes
        name="miembros_equipo_profesional"
        label={f.miembros_equipo_profesional}
        options={options.profesiones_centro}
        required
      />
      {PROFESSIONS.filter(profession => visible.profession(values, profession.slug)).map(profession => (
        <ProfessionRows key={profession.slug} profession={profession} />
      ))}
      {visible.otros_profesionales_descripcion(values) && (
        <CenterTextField name="otros_profesionales_descripcion" label={f.otros_profesionales_descripcion} multiline />
      )}
      <OptionCheckboxes
        name="miembros_equipo"
        label={f.miembros_equipo}
        options={options.miembros_equipo_interdisciplinar}
        required
      />
      {visible.otros_miembros(values) && <CenterTextField name="otros_miembros" label={f.otros_miembros} multiline />}
      <ChoiceRadios
        name="periodicidad_reuniones"
        label={f.periodicidad_reuniones}
        options={options.periodicidades_reunion}
        required
        row
      />
      {visible.periodicidad_otras(values) && <CenterTextField name="periodicidad_otras" label={f.periodicidad_otras} />}
      {visible.dias_semana(values) && (
        <OptionCheckboxes name="dias_semana" label={f.dias_semana} options={options.dias_laborables} />
      )}
    </Stack>
  )
}
