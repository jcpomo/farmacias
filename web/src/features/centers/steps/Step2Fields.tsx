'use client'

import { Stack } from '@mui/material'

import { es } from '@/i18n/es'

import { visible } from '../schemas/visibility'

import { CenterTextField, OptionCheckboxes, useCenterValues } from './controls'
import type { StepFieldsProps } from './types'

const f = es.centers.fields

/** Paso 2 — Tipología (regla 1). */
export function Step2Fields({ options }: StepFieldsProps) {
  const values = useCenterValues()

  return (
    <Stack spacing={2}>
      <OptionCheckboxes name="tipologia" label={f.tipologia} options={options.tipologias} required />
      {visible.tipologia_especificar(values) && (
        <CenterTextField
          name="tipologia_especificar"
          label={f.tipologia_especificar}
          placeholder={es.centers.help.tipologia_especificar}
          required
        />
      )}
    </Stack>
  )
}
