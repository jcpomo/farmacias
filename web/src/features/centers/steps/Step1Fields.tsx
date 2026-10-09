'use client'

import { Grid } from '@mui/material'

import { es } from '@/i18n/es'

import { CenterMultiSelect, CenterSelect, CenterTextField, ChoiceRadios, SectionTitle, YesNoRadios } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 1 — Datos del Centro. */
export function Step1Fields({ mode, options }: StepFieldsProps) {
  const internal = mode === 'internal'

  return (
    <Grid container spacing={2}>
      <Grid size={{ xs: 12, md: internal ? 8 : 12 }}>
        <CenterTextField name="nombre_centro" label={f.nombre_centro} required />
      </Grid>
      {internal && (
        <Grid size={{ xs: 12, md: 4 }}>
          <CenterSelect name="status" label={f.status} options={options.estados_centro} required />
        </Grid>
      )}
      <Grid size={12}>
        <CenterTextField name="direccion" label={f.direccion} />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="ciudad" label={f.ciudad} />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="provincia" label={f.provincia} />
      </Grid>
      <Grid size={{ xs: 6, md: 2 }}>
        <CenterTextField name="zip" label={f.zip} required />
      </Grid>
      <Grid size={{ xs: 6, md: 2 }}>
        <CenterTextField name="pais" label={f.pais} />
      </Grid>
      <Grid size={{ xs: 12, md: 6 }}>
        <CenterMultiSelect name="tipos_centro" label={f.tipos_centro} options={options.tipos_centro} required />
      </Grid>
      <Grid size={{ xs: 12, sm: 6, md: 3 }}>
        <ChoiceRadios name="gestion" label={f.gestion} options={options.publica_privada} required row />
      </Grid>
      <Grid size={{ xs: 12, sm: 6, md: 3 }}>
        <ChoiceRadios name="titularidad" label={f.titularidad} options={options.publica_privada} required row />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="plazas_autorizadas" label={f.plazas_autorizadas} numeric required />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="media_ocupacion" label={f.media_ocupacion} numeric required />
      </Grid>
      <Grid size={{ xs: 12, md: 4 }}>
        <CenterTextField name="plazas_ocupadas" label={f.plazas_ocupadas} numeric required />
      </Grid>
      <Grid size={12}>
        <YesNoRadios
          name="actividad_sanitaria"
          label={f.actividad_sanitaria}
          helperText={es.centers.help.actividad_sanitaria}
        />
      </Grid>
      <Grid size={12}>
        <SectionTitle>{es.centers.sections.autorizaciones}</SectionTitle>
      </Grid>
      <Grid size={{ xs: 12, md: 6 }}>
        <YesNoRadios name="deposito_medicamentos" label={f.deposito_medicamentos} />
      </Grid>
      <Grid size={{ xs: 12, md: 6 }}>
        <YesNoRadios name="servicio_farmacia" label={f.servicio_farmacia} />
      </Grid>
    </Grid>
  )
}
