'use client'

import { Autocomplete, TextField } from '@mui/material'
import { Controller, type Control } from 'react-hook-form'

import type { CenterChoice } from '@/features/centers/api'
import { es } from '@/i18n/es'
import type { ApiError } from '@/lib/api/errors'

import type { UserInput } from './schemas'

/**
 * Los 422 `center_ids.N` de la API (uno por posición del array enviado, todos a la vez) en un solo texto. El mensaje
 * nombra al técnico, no al centro: se antepone el nombre del centro de esa posición. `null` si no hay ninguno.
 */
export function centerErrorMessage(
  error: ApiError,
  centerIds: readonly number[],
  centers: readonly CenterChoice[]
): string | null {
  const messages = Object.entries(error.fieldErrors).flatMap(([key, list]) => {
    const index = /^center_ids\.(\d+)$/.exec(key)?.[1]
    const message = list[0]

    if (index === undefined || !message) return []

    const name = centers.find(center => center.id === centerIds[Number(index)])?.nombre_centro

    return [name ? `${name}: ${message}` : message]
  })

  return messages.length > 0 ? messages.join(' ') : null
}

type Props = {
  control: Control<UserInput>
  /** Centros que ya tiene el usuario (`user.centers`: los que ve quien edita). */
  current: CenterChoice[]
  /** Centros elegibles (`useCenterChoices`, que pide `UserForm` para nombrarlos también en los errores). */
  choices: CenterChoice[]
  loading: boolean
}

/**
 * Centros asignados (`center_user`) de un usuario cuyo rol tiene `centers.view_assigned_only` (spec §4). Los que ya
 * tiene y no están entre los elegibles (se piden 100) se añaden a las opciones para no quitárselos sin querer; los que
 * quien edita no ve no llegan de la API, y esta los conserva al guardar.
 */
export function AssignedCentersField({ control, current, choices, loading }: Props) {
  const options = [...choices, ...current.filter(center => !choices.some(choice => choice.id === center.id))]

  return (
    <Controller
      name="center_ids"
      control={control}
      render={({ field, fieldState }) => (
        <Autocomplete
          multiple
          options={options}
          loading={loading}
          value={options.filter(option => field.value.includes(option.id))}
          onChange={(_, selected) => field.onChange(selected.map(option => option.id))}
          onBlur={field.onBlur}
          getOptionLabel={option => option.nombre_centro}
          isOptionEqualToValue={(option, value) => option.id === value.id}
          renderInput={params => (
            <TextField
              {...params}
              label={es.users.fields.centers}
              error={!!fieldState.error}
              helperText={fieldState.error?.message ?? es.users.centersHelp}
            />
          )}
        />
      )}
    />
  )
}
