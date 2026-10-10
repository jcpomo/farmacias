'use client'

import AddOutlined from '@mui/icons-material/AddOutlined'
import DeleteOutline from '@mui/icons-material/DeleteOutline'
import { Box, Button, FormControlLabel, Grid, IconButton, Stack, Switch, TextField, Typography } from '@mui/material'
import { Controller, useFieldArray, useFormContext } from 'react-hook-form'

import { es } from '@/i18n/es'
import { fieldError } from '@/lib/forms/fields'

import { emptyItem, MAX_ITEMS, type ShipmentFormValues } from './schemas/form'

const t = es.shipments
const ti = t.item

type ItemTextField = 'name' | 'national_code' | 'quantity' | 'batch' | 'notes'

/** Líneas de medicación libres. Las filas que se dejan vacías no se envían (`toShipmentPayload`). */
export function ShipmentItemsEditor() {
  const { control, register, formState } = useFormContext<ShipmentFormValues>()
  const { fields, append, remove } = useFieldArray({ control, name: 'items' })
  // Con el array registrado, RHF deja el error de la lista (más de 200 líneas) en `items.root`.
  const listError = fieldError(formState.errors, 'items.root') ?? fieldError(formState.errors, 'items')
  const full = fields.length >= MAX_ITEMS

  return (
    <Stack spacing={2}>
      <Typography variant="body2" color="text.secondary">
        {t.itemsHelp}
      </Typography>
      {fields.map((row, index) => {
        const error = (name: ItemTextField | 'expiry_date') => fieldError(formState.errors, `items.${index}.${name}`)
        const named = (label: string) => `${label} (${t.itemTitle(index + 1)})`
        const text = (name: ItemTextField, label: string, numeric = false) => (
          <TextField
            label={label}
            fullWidth
            {...register(`items.${index}.${name}`)}
            error={error(name) !== undefined}
            helperText={error(name)}
            slotProps={{ htmlInput: { 'aria-label': named(label), inputMode: numeric ? 'numeric' : undefined } }}
          />
        )

        return (
          <Box
            key={row.id}
            component="fieldset"
            aria-label={t.itemTitle(index + 1)}
            sx={{ m: 0, p: 2, border: 1, borderColor: 'divider', borderRadius: 1 }}
          >
            <Grid container spacing={2} alignItems="center">
              <Grid size={{ xs: 12, md: 5 }}>{text('name', ti.name)}</Grid>
              <Grid size={{ xs: 6, md: 2 }}>{text('quantity', ti.quantity, true)}</Grid>
              <Grid size={{ xs: 6, md: 2 }}>{text('national_code', ti.national_code)}</Grid>
              <Grid size={{ xs: 6, md: 3 }}>{text('batch', ti.batch)}</Grid>
              <Grid size={{ xs: 6, md: 3 }}>
                <TextField
                  type="date"
                  label={ti.expiry_date}
                  fullWidth
                  {...register(`items.${index}.expiry_date`)}
                  error={error('expiry_date') !== undefined}
                  helperText={error('expiry_date')}
                  slotProps={{
                    inputLabel: { shrink: true },
                    htmlInput: { 'aria-label': named(ti.expiry_date) },
                  }}
                />
              </Grid>
              <Grid size={{ xs: 12, md: 6 }}>{text('notes', ti.notes)}</Grid>
              <Grid size={{ xs: 8, md: 2 }}>
                <Controller
                  name={`items.${index}.requires_cold_chain`}
                  control={control}
                  render={({ field }) => (
                    <FormControlLabel
                      label={ti.requires_cold_chain}
                      control={
                        <Switch
                          checked={field.value}
                          onChange={(_, checked) => field.onChange(checked)}
                          onBlur={field.onBlur}
                          inputRef={field.ref}
                          slotProps={{ input: { 'aria-label': named(ti.requires_cold_chain) } }}
                        />
                      }
                    />
                  )}
                />
              </Grid>
              <Grid size={{ xs: 4, md: 1 }} sx={{ textAlign: 'right' }}>
                <IconButton aria-label={t.removeItemAria(index + 1)} onClick={() => remove(index)}>
                  <DeleteOutline />
                </IconButton>
              </Grid>
            </Grid>
          </Box>
        )
      })}
      {listError && (
        <Typography color="error" variant="body2" role="alert">
          {listError}
        </Typography>
      )}
      {full && (
        <Typography color="text.secondary" variant="body2">
          {t.validation.maxItems}
        </Typography>
      )}
      <Box>
        <Button startIcon={<AddOutlined />} onClick={() => append(emptyItem())} disabled={full}>
          {t.addItem}
        </Button>
      </Box>
    </Stack>
  )
}
