'use client'

import { Card, CardContent, FormControlLabel, Grid, MenuItem, Switch, TextField, Typography } from '@mui/material'
import { useId, type ReactNode } from 'react'
import { Controller, useFormContext, useWatch } from 'react-hook-form'

import { es } from '@/i18n/es'
import type { NamedRef } from '@/lib/api/types'
import { fieldError } from '@/lib/forms/fields'

import { useDriverCandidates, usePharmacyCenterChoices } from './api'
import { TYPE_OPTIONS } from './labels'
import type { ShipmentFormValues } from './schemas/form'
import { ShipmentItemsEditor } from './ShipmentItemsEditor'

const t = es.shipments
const f = t.fields

/** Farmacia, centro y conductor guardados del albarán que se edita. */
export type SavedChoices = { pharmacy: NamedRef; center: NamedRef | null; driver: NamedRef | null }

type Option = { value: string; label: string }

const toOption = (ref: NamedRef): Option => ({ value: String(ref.id), label: ref.name })

/** Añade el valor guardado si la lista ya no lo trae (p. ej. un conductor desactivado): la API decidirá al guardar. */
function withSaved(options: NamedRef[], saved: NamedRef | null | undefined): NamedRef[] {
  return saved && !options.some(option => option.id === saved.id) ? [saved, ...options] : options
}

function Section({ title, children }: { title: string; children: ReactNode }) {
  const titleId = useId()

  return (
    <Card component="section" aria-labelledby={titleId}>
      <CardContent>
        <Typography id={titleId} variant="h3" component="h2" mb={2}>
          {title}
        </Typography>
        {children}
      </CardContent>
    </Card>
  )
}

type TextName =
  | 'scheduled_at'
  | 'num_packages'
  | 'num_containers'
  | 'container_serials'
  | 'other_products'
  | 'room_cooler_serial'
  | 'cold_chain_cooler_serial'
  | 'notes'

function TextInput({
  name,
  numeric,
  multiline,
  dateTime,
}: {
  name: TextName
  numeric?: boolean
  multiline?: boolean
  dateTime?: boolean
}) {
  const { register, formState } = useFormContext<ShipmentFormValues>()
  const message = fieldError(formState.errors, name)

  return (
    <TextField
      label={f[name]}
      type={dateTime ? 'datetime-local' : undefined}
      fullWidth
      multiline={multiline}
      minRows={multiline ? 3 : undefined}
      {...register(name)}
      error={message !== undefined}
      helperText={message}
      slotProps={{
        htmlInput: numeric ? { inputMode: 'numeric' } : undefined,
        inputLabel: dateTime ? { shrink: true } : undefined,
      }}
    />
  )
}

type SwitchName =
  'has_food_box' | 'has_diapers' | 'documentation_included' | 'has_room_cooler' | 'has_cold_chain_cooler'

function SwitchInput({ name }: { name: SwitchName }) {
  const { control } = useFormContext<ShipmentFormValues>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field }) => (
        <FormControlLabel
          label={f[name]}
          control={
            <Switch
              checked={field.value}
              onChange={(_, checked) => field.onChange(checked)}
              onBlur={field.onBlur}
              inputRef={field.ref}
            />
          }
        />
      )}
    />
  )
}

type SelectName = 'type' | 'pharmacy_id' | 'center_id' | 'driver_id'

function SelectInput({
  name,
  options,
  required,
  disabled,
  helperText,
  onPicked,
}: {
  name: SelectName
  options: readonly Option[]
  required?: boolean
  disabled?: boolean
  helperText?: string
  onPicked?: () => void
}) {
  const { control } = useFormContext<ShipmentFormValues>()

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState }) => (
        <TextField
          select
          fullWidth
          label={f[name]}
          required={required}
          disabled={disabled}
          value={field.value}
          onChange={event => {
            field.onChange(event.target.value)
            onPicked?.()
          }}
          onBlur={field.onBlur}
          inputRef={field.ref}
          error={!!fieldState.error}
          helperText={fieldState.error?.message ?? helperText}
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

/** Ayuda de un selector que depende de la farmacia: elegirla antes, error de carga o lista vacía. */
function dependentHelp(
  pharmacyId: number | null,
  query: { data: unknown[] | undefined; isError: boolean },
  empty: string,
  failed: string
): string | undefined {
  if (pharmacyId === null) return t.chooseCenterFirst
  if (query.isError) return failed
  if (query.data && query.data.length === 0) return empty

  return undefined
}

/** Secciones del formulario de albarán (alta y edición). Lee el formulario del `FormProvider` de `ShipmentForm`. */
export function ShipmentFormFields({ pharmacies, saved }: { pharmacies: NamedRef[]; saved?: SavedChoices }) {
  const { control, setValue } = useFormContext<ShipmentFormValues>()
  const [pharmacyValue, hasRoomCooler, hasColdChainCooler] = useWatch({
    control,
    name: ['pharmacy_id', 'has_room_cooler', 'has_cold_chain_cooler'],
  })
  const pharmacyId = pharmacyValue === '' ? null : Number(pharmacyValue)
  const centers = usePharmacyCenterChoices(pharmacyId)
  const drivers = useDriverCandidates(pharmacyId)
  // El centro y el conductor guardados solo valen con su farmacia.
  const keepSaved = saved !== undefined && pharmacyId === saved.pharmacy.id

  const pharmacyOptions = withSaved(pharmacies, saved?.pharmacy).map(toOption)
  const centerOptions = withSaved(
    (centers.data ?? []).map(center => ({ id: center.id, name: center.nombre_centro })),
    keepSaved ? saved.center : null
  ).map(toOption)
  const driverOptions = [
    { value: '', label: t.noDriver },
    ...withSaved(drivers.data ?? [], keepSaved ? saved.driver : null).map(toOption),
  ]

  // Otra farmacia: el centro y el conductor elegidos pueden no valer (la farmacia debe atender el centro y el
  // conductor debe verla). Se vacían en el mismo cambio, no en un efecto.
  const onPharmacyPicked = () => {
    setValue('center_id', '', { shouldDirty: true })
    setValue('driver_id', '', { shouldDirty: true })
  }

  return (
    <>
      <Section title={t.sections.destination}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 4 }}>
            <SelectInput name="type" options={TYPE_OPTIONS} required />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <SelectInput name="pharmacy_id" options={pharmacyOptions} required onPicked={onPharmacyPicked} />
          </Grid>
          <Grid size={{ xs: 12, md: 4 }}>
            <SelectInput
              name="center_id"
              options={centerOptions}
              required
              disabled={pharmacyId === null}
              helperText={dependentHelp(pharmacyId, centers, t.noCenters, t.centersError)}
            />
          </Grid>
        </Grid>
      </Section>
      <Section title={t.sections.schedule}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextInput name="scheduled_at" dateTime />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SelectInput
              name="driver_id"
              options={driverOptions}
              disabled={pharmacyId === null}
              helperText={dependentHelp(pharmacyId, drivers, t.noCandidates, t.candidatesError)}
            />
          </Grid>
        </Grid>
      </Section>
      <Section title={t.sections.load}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 6, md: 3 }}>
            <TextInput name="num_packages" numeric />
          </Grid>
          <Grid size={{ xs: 6, md: 3 }}>
            <TextInput name="num_containers" numeric />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextInput name="container_serials" />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <TextInput name="other_products" />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SwitchInput name="has_food_box" />
            <SwitchInput name="has_diapers" />
            <SwitchInput name="documentation_included" />
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SwitchInput name="has_room_cooler" />
            {hasRoomCooler && <TextInput name="room_cooler_serial" />}
          </Grid>
          <Grid size={{ xs: 12, md: 6 }}>
            <SwitchInput name="has_cold_chain_cooler" />
            {hasColdChainCooler && <TextInput name="cold_chain_cooler_serial" />}
          </Grid>
        </Grid>
      </Section>
      <Section title={t.sections.items}>
        <ShipmentItemsEditor />
      </Section>
      <Section title={t.sections.notes}>
        <TextInput name="notes" multiline />
      </Section>
    </>
  )
}
