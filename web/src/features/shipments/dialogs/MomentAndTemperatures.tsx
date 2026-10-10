'use client'

import { TextField } from '@mui/material'
import { useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import type { Coolers, TemperatureFieldValues } from '../schemas/actions'

const d = es.shipments.dialogs

/**
 * Fecha y hora opcional de lo ocurrido y la temperatura de cada nevera que lleva el albarán. Sin `inputMode`
 * decimal: en iOS ese teclado no tiene el signo menos (la cadena de frío puede bajar de 0 °C).
 */
export function MomentAndTemperatures({ coolers }: { coolers: Coolers }) {
  const { register, formState } = useFormContext<TemperatureFieldValues>()
  const error = (name: keyof TemperatureFieldValues) => fieldError(formState.errors, name)

  return (
    <>
      {coolers.room && (
        <TextField
          label={d.roomTemp}
          required
          {...register('room_temp')}
          error={error('room_temp') !== undefined}
          helperText={error('room_temp')}
        />
      )}
      {coolers.cold_chain && (
        <TextField
          label={d.coldChainTemp}
          required
          {...register('cold_chain_temp')}
          error={error('cold_chain_temp') !== undefined}
          helperText={error('cold_chain_temp')}
        />
      )}
      <TextField
        type="datetime-local"
        label={d.occurredAt}
        {...register('occurred_at')}
        error={error('occurred_at') !== undefined}
        helperText={error('occurred_at') ?? d.occurredAtHelp}
        slotProps={{ inputLabel: { shrink: true } }}
      />
    </>
  )
}
