'use client'

import { MenuItem, TextField } from '@mui/material'

import { es } from '@/i18n/es'

export type FilterOption<V extends string> = { value: V; label: string }

type Props<V extends string> = {
  label: string
  value: V | ''
  options: readonly FilterOption<V>[]
  onChange: (value: V | '') => void
  allLabel?: string
}

export function FilterSelect<V extends string>({
  label,
  value,
  options,
  onChange,
  allLabel = es.common.all,
}: Props<V>) {
  return (
    <TextField
      select
      label={label}
      value={value}
      onChange={event => onChange(event.target.value as V | '')}
      sx={{ maxWidth: 220 }}
    >
      <MenuItem value="">{allLabel}</MenuItem>
      {options.map(option => (
        <MenuItem key={option.value} value={option.value}>
          {option.label}
        </MenuItem>
      ))}
    </TextField>
  )
}
