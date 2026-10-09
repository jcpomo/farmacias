'use client'

import { Autocomplete, Grid, Stack, TextField, Typography } from '@mui/material'
import { Controller, useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import { plantasFor } from '../options'
import { plantasCount, type CenterForm } from '../schemas/form'
import { EQUIPMENT_FIELDS } from '../schemas/step6'
import { visible } from '../schemas/visibility'

import { CenterTextField, OptionCheckboxes, SectionTitle, useCenterValues, YesNoRadios } from './controls'
import type { PharmacyOption, StepFieldsProps } from './types'

const f = es.centers.fields
const s = es.centers.sections

function PharmacySelect({ options }: { options: PharmacyOption[] }) {
  const { control, clearErrors } = useFormContext<CenterForm>()

  return (
    <Controller
      name="pharmacy_ids"
      control={control}
      render={({ field, fieldState }) => (
        <Autocomplete
          multiple
          options={options}
          value={options.filter(option => field.value.includes(option.id))}
          onChange={(_, selected) => {
            clearErrors('pharmacy_ids')
            field.onChange(selected.map(option => option.id))
          }}
          onBlur={field.onBlur}
          getOptionLabel={option => (option.foreign ? `${option.name} (${es.centers.foreignPharmacy})` : option.name)}
          getOptionDisabled={option => option.foreign === true}
          isOptionEqualToValue={(option, value) => option.id === value.id}
          renderInput={params => (
            <TextField
              {...params}
              label={f.pharmacy_ids}
              required
              error={!!fieldState.error}
              helperText={fieldState.error?.message}
            />
          )}
        />
      )}
    />
  )
}

/** Paso 6 — Recursos disponibles para el servicio de atención farmacéutica (regla 9). */
export function Step6Fields({ mode, options, pharmacyOptions = [] }: StepFieldsProps) {
  const values = useCenterValues()
  const plantas = plantasFor(plantasCount(values) ?? 0)
  const plantaOptions = options.plantas.filter(option => plantas.includes(option.value))

  return (
    <Stack spacing={3}>
      {mode === 'internal' && <PharmacySelect options={pharmacyOptions} />}
      <SectionTitle>{s.espacios}</SectionTitle>
      <YesNoRadios name="tiene_espacio_farmacia" label={f.tiene_espacio_farmacia} />
      {visible.espacio_farmacia(values) && (
        <>
          <OptionCheckboxes name="ubicacion_farmacia" label={f.ubicacion_farmacia} options={plantaOptions} required />
          <CenterTextField name="superficie_farmacia" label={f.superficie_farmacia} numeric />
          <YesNoRadios name="acceso_sanitario" label={f.acceso_sanitario} />
          <YesNoRadios name="senalizado" label={f.senalizado} />
        </>
      )}
      <SectionTitle>{s.equipamiento}</SectionTitle>
      <Typography variant="body2" color="text.secondary">
        {s.almacen}
      </Typography>
      <Grid container spacing={2}>
        {EQUIPMENT_FIELDS.map(name => (
          <Grid key={name} size={{ xs: 12, md: 6 }}>
            <YesNoRadios name={name} label={f[name]} />
          </Grid>
        ))}
      </Grid>
      <OptionCheckboxes name="custodia" label={f.custodia} options={options.lugares_custodia} required />
      <OptionCheckboxes
        name="sistema_distribucion"
        label={f.sistema_distribucion}
        options={options.sistemas_distribucion}
        required
      />
      <YesNoRadios name="otro_almacen" label={f.otro_almacen} />
      {visible.donde_otro_almacen(values) && <CenterTextField name="donde_otro_almacen" label={f.donde_otro_almacen} />}
    </Stack>
  )
}
