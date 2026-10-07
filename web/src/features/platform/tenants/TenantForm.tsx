'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import { Alert, Button, Card, CardContent, Grid, MenuItem, Stack, TextField, Typography } from '@mui/material'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useSnackbar } from 'notistack'
import { Controller, useForm, type Path } from 'react-hook-form'

import { usePricing } from '@/features/billing/api'
import { PlanSelector } from '@/features/billing/PlanSelector'
import { es } from '@/i18n/es'
import { applyFieldErrors } from '@/lib/api/fieldErrors'
import { toApiError } from '@/lib/api/errors'

import { useCreateTenant } from './api'
import { TENANT_CREATE_FIELDS, tenantCreateSchema, type TenantCreateInput } from './schemas'

const t = es.platform.tenants

type FieldDef = {
  name: Path<TenantCreateInput>
  label: string
  md?: number
  multiline?: boolean
  helper?: string
  type?: string
}

const sections: { title: string; fields: FieldDef[] }[] = [
  {
    title: t.sectionTenant,
    fields: [
      { name: 'tenant.name', label: t.name, md: 6 },
      { name: 'tenant.cif', label: t.cif, md: 6 },
      { name: 'tenant.contact_email', label: t.contactEmail, md: 6, type: 'email' },
      { name: 'tenant.contact_phone', label: t.contactPhone, md: 6 },
      { name: 'tenant.notes', label: t.notes, md: 12, multiline: true },
    ],
  },
  {
    title: t.sectionPharmacy,
    fields: [
      { name: 'pharmacy.name', label: t.pharmacyName, md: 6 },
      { name: 'pharmacy.nif', label: t.nif, md: 6 },
      { name: 'pharmacy.address', label: t.address, md: 12 },
      { name: 'pharmacy.city', label: t.city, md: 4 },
      { name: 'pharmacy.province', label: t.province, md: 4 },
      { name: 'pharmacy.zip_code', label: t.zipCode, md: 4 },
      { name: 'pharmacy.phone', label: t.phone, md: 6 },
    ],
  },
  {
    title: t.sectionOwner,
    fields: [
      { name: 'owner.name', label: t.ownerName, md: 6 },
      { name: 'owner.last_name', label: t.ownerLastName, md: 6 },
      { name: 'owner.email', label: t.ownerEmail, md: 6, type: 'email', helper: t.ownerHelp },
      { name: 'owner.phone', label: t.phone, md: 6 },
    ],
  },
]

function errorAt(errors: object, path: string): string | undefined {
  const value = path
    .split('.')
    .reduce<unknown>(
      (acc, key) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[key] : undefined),
      errors
    )

  return value && typeof value === 'object' && 'message' in value && typeof value.message === 'string'
    ? value.message
    : undefined
}

export function TenantForm({ defaultValues, demoLabel }: { defaultValues: TenantCreateInput; demoLabel?: string }) {
  const router = useRouter()
  const { enqueueSnackbar } = useSnackbar()
  const createTenant = useCreateTenant()
  const pricing = usePricing()
  const { register, control, handleSubmit, formState, setError } = useForm<TenantCreateInput>({
    resolver: zodResolver(tenantCreateSchema),
    defaultValues,
  })

  const onSubmit = handleSubmit(async values => {
    try {
      const tenant = await createTenant.mutateAsync(values)
      enqueueSnackbar(t.created, { variant: 'success' })
      router.push(`/platform/tenants/${tenant.id}`)
    } catch (error) {
      const apiError = toApiError(error)
      if (!applyFieldErrors(apiError, setError, TENANT_CREATE_FIELDS))
        enqueueSnackbar(apiError.fieldErrors.demo_request_id?.[0] ?? apiError.message, { variant: 'error' })
    }
  })

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      {demoLabel && <Alert severity="info">{demoLabel}</Alert>}
      {sections.map(section => (
        <Card key={section.title}>
          <CardContent>
            <Typography variant="h3" mb={2}>
              {section.title}
            </Typography>
            <Grid container spacing={2}>
              {section.fields.map(field => {
                const message = errorAt(formState.errors, field.name)

                return (
                  <Grid key={field.name} size={{ xs: 12, md: field.md ?? 6 }}>
                    <TextField
                      label={field.label}
                      type={field.type}
                      multiline={field.multiline}
                      minRows={field.multiline ? 3 : undefined}
                      {...register(field.name)}
                      error={!!message}
                      helperText={message ?? field.helper}
                    />
                  </Grid>
                )
              })}
            </Grid>
          </CardContent>
        </Card>
      ))}
      <Card>
        <CardContent>
          <Typography variant="h3" mb={2}>
            {es.platform.billing.plan}
          </Typography>
          <Stack spacing={2}>
            <Controller
              name="billing_mode"
              control={control}
              render={({ field }) => (
                <TextField
                  select
                  label={es.platform.billing.mode}
                  value={field.value}
                  onChange={field.onChange}
                  onBlur={field.onBlur}
                  inputRef={field.ref}
                  error={!!formState.errors.billing_mode}
                  helperText={formState.errors.billing_mode?.message}
                  sx={{ maxWidth: 320 }}
                >
                  {(Object.keys(es.platform.billing.modes) as (keyof typeof es.platform.billing.modes)[]).map(key => (
                    <MenuItem key={key} value={key}>
                      {es.platform.billing.modes[key]}
                    </MenuItem>
                  ))}
                </TextField>
              )}
            />
            <Controller
              name="plan"
              control={control}
              render={({ field }) => (
                <PlanSelector
                  value={field.value}
                  onChange={field.onChange}
                  pricing={pricing.data}
                  pricingError={pricing.error ? toApiError(pricing.error).message : undefined}
                />
              )}
            />
            {(['pharmacies', 'centers', 'users'] as const).map(key => {
              const message = formState.errors.plan?.[key]?.message

              return message ? (
                <Alert key={key} severity="error">
                  {message}
                </Alert>
              ) : null
            })}
          </Stack>
        </CardContent>
      </Card>
      <Stack direction="row" justifyContent="flex-end" spacing={2}>
        <Button component={Link} href="/platform/tenants">
          {es.common.cancel}
        </Button>
        <Button type="submit" variant="contained" disabled={formState.isSubmitting}>
          {t.create}
        </Button>
      </Stack>
    </Stack>
  )
}
