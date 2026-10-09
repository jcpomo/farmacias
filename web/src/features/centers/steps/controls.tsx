'use client'

import {
  Checkbox,
  FormControl,
  FormControlLabel,
  FormGroup,
  FormHelperText,
  FormLabel,
  MenuItem,
  Radio,
  RadioGroup,
  Stack,
  Switch,
  TextField,
  Typography,
} from '@mui/material'
import { useId, type ReactNode } from 'react'
import { Controller, useFormContext, useWatch, type Path } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { OptionItem } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import type { CenterForm } from '../schemas/form'

export type CenterFieldName = Path<CenterForm>

type BaseProps = { name: CenterFieldName; label: string; required?: boolean }

const YES_NO: readonly OptionItem[] = [
  { value: 'true', label: es.common.yes },
  { value: 'false', label: es.common.no },
]

/**
 * El formulario entero, re-renderizando al cambiar (para las reglas condicionales). Sin `watch()` de `useForm`, que el
 * lint de React Compiler marca. `compute` compara con `deepEqual`: se clona para que un cambio se detecte siempre.
 */
export function useCenterValues(): CenterForm {
  const { control } = useFormContext<CenterForm>()

  return useWatch({ control, compute: (values: CenterForm) => structuredClone(values) })
}

export function SectionTitle({ children, id }: { children: ReactNode; id?: string }) {
  return (
    <Typography id={id} component="h3" variant="subtitle1" fontWeight={600}>
      {children}
    </Typography>
  )
}

type TextProps = BaseProps & {
  multiline?: boolean
  placeholder?: string
  helperText?: string
  numeric?: boolean
  type?: 'email' | 'tel' | 'time'
}

export function CenterTextField({
  name,
  label,
  required,
  multiline,
  placeholder,
  helperText,
  numeric,
  type,
}: TextProps) {
  const { register, formState, clearErrors } = useFormContext<CenterForm>()
  const message = fieldError(formState.errors, name)

  return (
    <TextField
      label={label}
      required={required}
      type={type}
      multiline={multiline}
      minRows={multiline ? 3 : undefined}
      placeholder={placeholder}
      fullWidth
      {...register(name, { onChange: () => clearErrors(name) })}
      error={message !== undefined}
      helperText={message ?? helperText}
      slotProps={{
        htmlInput: numeric ? { inputMode: 'numeric' } : undefined,
        inputLabel: type === 'time' ? { shrink: true } : undefined,
      }}
    />
  )
}

type OptionsProps = BaseProps & { options: readonly OptionItem[] }

export function CenterSelect({ name, label, options, required }: OptionsProps) {
  const { control, clearErrors } = useFormContext<CenterForm>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => (
        <TextField
          select
          fullWidth
          label={label}
          required={required}
          value={(field.value as string | null) ?? ''}
          onChange={event => {
            clearErrors(name)
            field.onChange(event.target.value)
          }}
          onBlur={field.onBlur}
          inputRef={field.ref}
          error={!!fieldState.error}
          helperText={fieldState.error?.message}
        >
          {options.map(option => (
            <MenuItem key={option.value} value={option.value}>
              {option.label}
            </MenuItem>
          ))}
        </TextField>
      )}
    />
  )
}

export function CenterMultiSelect({ name, label, options, required }: OptionsProps) {
  const { control, clearErrors } = useFormContext<CenterForm>()
  const labelOf = (value: string) => options.find(option => option.value === value)?.label ?? value

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => (
        <TextField
          select
          fullWidth
          label={label}
          required={required}
          value={(field.value as string[] | null) ?? []}
          onChange={event => {
            const value: unknown = event.target.value
            clearErrors(name)
            field.onChange(Array.isArray(value) ? value.map(String) : String(value).split(',').filter(Boolean))
          }}
          onBlur={field.onBlur}
          inputRef={field.ref}
          error={!!fieldState.error}
          helperText={fieldState.error?.message}
          slotProps={{
            select: { multiple: true, renderValue: selected => (selected as string[]).map(labelOf).join(', ') },
          }}
        >
          {options.map(option => (
            <MenuItem key={option.value} value={option.value}>
              {option.label}
            </MenuItem>
          ))}
        </TextField>
      )}
    />
  )
}

type RadioProps = OptionsProps & { row?: boolean; helperText?: string }

/** Grupo de radios con `fieldset` + `legend`: el `radiogroup` toma su nombre de la leyenda. */
function RadioField({
  name,
  label,
  options,
  required,
  row,
  helperText,
  toValue,
  fromValue,
}: RadioProps & { toValue: (value: unknown) => string; fromValue: (value: string) => unknown }) {
  const { control, clearErrors } = useFormContext<CenterForm>()
  const labelId = useId()
  const messageId = useId()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => {
        const message = fieldState.error?.message ?? helperText

        return (
          <FormControl component="fieldset" error={!!fieldState.error} required={required}>
            <FormLabel component="legend" id={labelId}>
              {label}
            </FormLabel>
            <RadioGroup
              aria-labelledby={labelId}
              aria-describedby={message ? messageId : undefined}
              row={row}
              name={field.name}
              value={toValue(field.value)}
              onChange={(_, value) => {
                clearErrors(name)
                field.onChange(fromValue(value))
              }}
            >
              {options.map(option => (
                <FormControlLabel
                  key={option.value}
                  value={option.value}
                  control={<Radio slotProps={{ input: { 'aria-invalid': fieldState.error ? true : undefined } }} />}
                  label={option.label}
                />
              ))}
            </RadioGroup>
            {message && <FormHelperText id={messageId}>{message}</FormHelperText>}
          </FormControl>
        )
      }}
    />
  )
}

export function ChoiceRadios(props: RadioProps) {
  return (
    <RadioField {...props} toValue={value => (typeof value === 'string' ? value : '')} fromValue={value => value} />
  )
}

/** Sí/No del anexo: guarda `true`/`false` (nunca «si»/«no»); sin responder es `null`. */
export function YesNoRadios({ name, label, required = true, helperText }: BaseProps & { helperText?: string }) {
  return (
    <RadioField
      name={name}
      label={label}
      required={required}
      helperText={helperText}
      options={YES_NO}
      row
      toValue={value => (value === true ? 'true' : value === false ? 'false' : '')}
      fromValue={value => value === 'true'}
    />
  )
}

/** Casillas de una lista de opciones; guarda los slugs en el orden del catálogo. */
export function OptionCheckboxes({ name, label, options, required }: OptionsProps) {
  const { control, clearErrors } = useFormContext<CenterForm>()
  const errorId = useId()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => {
        const selected = (field.value as string[] | null) ?? []
        const toggle = (value: string, checked: boolean) => {
          const next = checked ? [...selected, value] : selected.filter(item => item !== value)
          clearErrors(name)
          // Los valores que no están entre las opciones (p. ej. plantas que ya no existen) se conservan.
          const known = options.map(option => option.value)
          field.onChange([...known.filter(item => next.includes(item)), ...next.filter(item => !known.includes(item))])
        }

        return (
          <FormControl
            component="fieldset"
            error={!!fieldState.error}
            required={required}
            aria-describedby={fieldState.error ? errorId : undefined}
          >
            <FormLabel component="legend">{label}</FormLabel>
            <FormGroup>
              {options.map(option => (
                <FormControlLabel
                  key={option.value}
                  label={option.label}
                  control={
                    <Checkbox
                      slotProps={{ input: { 'aria-invalid': fieldState.error ? true : undefined } }}
                      checked={selected.includes(option.value)}
                      onChange={(_, checked) => toggle(option.value, checked)}
                    />
                  }
                />
              ))}
            </FormGroup>
            {fieldState.error && <FormHelperText id={errorId}>{fieldState.error.message}</FormHelperText>}
          </FormControl>
        )
      }}
    />
  )
}

export function CenterSwitch({
  name,
  label,
  helperText,
  error,
}: {
  name: CenterFieldName
  label: string
  helperText?: string
  error?: string
}) {
  const { control } = useFormContext<CenterForm>()
  const helperId = useId()
  const errorId = useId()
  const describedBy = [helperText ? helperId : null, error ? errorId : null].filter(Boolean).join(' ') || undefined

  return (
    <Controller
      name={name}
      control={control}
      render={({ field }) => (
        <Stack>
          <FormControlLabel
            label={label}
            control={
              <Switch
                checked={field.value === true}
                onChange={(_, checked) => field.onChange(checked)}
                onBlur={field.onBlur}
                inputRef={field.ref}
                slotProps={{ input: { 'aria-describedby': describedBy } }}
              />
            }
          />
          {helperText && <FormHelperText id={helperId}>{helperText}</FormHelperText>}
          {error && (
            <FormHelperText id={errorId} error>
              {error}
            </FormHelperText>
          )}
        </Stack>
      )}
    />
  )
}
