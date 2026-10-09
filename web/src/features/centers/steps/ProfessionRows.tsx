'use client'

import { Grid, Stack } from '@mui/material'
import { useEffect } from 'react'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'

import type { Profession } from '../options'
import { professionCount, resizeRows, type CenterForm } from '../schemas/form'

import { CenterTextField, useCenterValues } from './controls'

const f = es.centers.fields

/** Cantidad de una profesión y sus filas (regla 4): se pintan tantas filas como la cantidad y nunca se descarta lo escrito. */
export function ProfessionRows({ profession }: { profession: Profession }) {
  const { getValues, setValue } = useFormContext<CenterForm>()
  const values = useCenterValues()
  const labels = es.centers.professions[profession.slug]
  const count = professionCount(values[profession.count])

  // Solo se añaden filas vacías hasta la cantidad: si baja o el campo se vacía, las filas se conservan (ocultas) por si se
  // vuelve a subir, y el esquema y el envío usan solo las primeras `count`.
  useEffect(() => {
    if (count === null) return

    const rows = getValues(profession.rows)
    if (rows.length < count) setValue(profession.rows, resizeRows(rows, count), { shouldDirty: true })
  }, [count, getValues, setValue, profession.rows])

  return (
    <Stack spacing={2}>
      <CenterTextField name={profession.count} label={f.cantidad(labels.plural)} numeric />
      {values[profession.rows].slice(0, count ?? 0).map((_, index) => (
        <Grid container spacing={2} key={index}>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${profession.rows}.${index}.nombre`}
              label={f.row(labels.singular, index + 1, f.rowParts.nombre)}
              required
            />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${profession.rows}.${index}.telefono`}
              label={f.row(labels.singular, index + 1, f.rowParts.telefono)}
              type="tel"
            />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <CenterTextField
              name={`${profession.rows}.${index}.email`}
              label={f.row(labels.singular, index + 1, f.rowParts.email)}
              type="email"
            />
          </Grid>
        </Grid>
      ))}
    </Stack>
  )
}
