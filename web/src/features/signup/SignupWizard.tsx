'use client'

import { zodResolver } from '@hookform/resolvers/zod'
import {
  Alert,
  AlertTitle,
  Box,
  Button,
  Checkbox,
  FormControlLabel,
  FormHelperText,
  Grid,
  Link as MuiLink,
  Stack,
  Step,
  StepLabel,
  Stepper,
  TextField,
} from '@mui/material'
import Link from 'next/link'
import { useState } from 'react'
import { Controller, useForm } from 'react-hook-form'

import { PlanSelector } from '@/features/billing/PlanSelector'
import { usePricing } from '@/features/billing/api'
import { CaptchaField } from '@/features/captcha/CaptchaField'
import { es } from '@/i18n/es'
import { publicApi } from '@/lib/api/client'
import { toApiError } from '@/lib/api/errors'
import { applyFieldErrors } from '@/lib/api/fieldErrors'

import { emptySignup, SIGNUP_FIELDS, signupSchema, STEP_FIELDS, type SignupInput } from './schemas'

const s = es.signup

export function SignupWizard() {
  const pricing = usePricing()
  const [step, setStep] = useState(0)
  const [done, setDone] = useState<string | null>(null)
  const [formError, setFormError] = useState<string | null>(null)
  // Cambiarla monta un widget de Turnstile nuevo: el token es de un solo uso.
  const [captchaKey, setCaptchaKey] = useState(0)
  const { control, register, handleSubmit, trigger, setError, setValue, clearErrors, formState } = useForm<SignupInput>(
    {
      resolver: zodResolver(signupSchema),
      defaultValues: emptySignup,
    }
  )
  const err = (path: string) =>
    path
      .split('.')
      .reduce<unknown>(
        (acc, key) => (acc && typeof acc === 'object' ? (acc as Record<string, unknown>)[key] : undefined),
        formState.errors
      ) as { message?: string } | undefined

  if (done) {
    return (
      <Stack spacing={2}>
        <Alert severity="success">
          <AlertTitle>{s.doneTitle}</AlertTitle>
          {done}
        </Alert>
        <Button component={Link} href="/login" variant="contained">
          {s.goToLogin}
        </Button>
      </Stack>
    )
  }

  const next = async () => {
    if (await trigger(STEP_FIELDS[step])) setStep(step + 1)
  }

  const onSubmit = handleSubmit(async values => {
    setFormError(null)
    try {
      const response = await publicApi.post<{ data: { message: string } }>('/public/signup', values)
      setDone(response.data.data.message)
    } catch (error) {
      const apiError = toApiError(error)
      // El token ya se ha gastado (o caducado): cualquier reintento necesita otro.
      setValue('captcha_token', '')
      setCaptchaKey(key => key + 1)
      if (applyFieldErrors(apiError, setError, SIGNUP_FIELDS)) {
        const target = STEP_FIELDS.findIndex(fields => fields.some(field => field in apiError.fieldErrors))
        if (target >= 0) setStep(target)
      } else {
        setFormError(apiError.status === 429 ? s.tooManyRequests : apiError.message)
      }
    }
  })

  const field = (name: Parameters<typeof register>[0], label: string, helper?: string, autoComplete?: string) => (
    <TextField
      label={label}
      autoComplete={autoComplete}
      {...register(name)}
      error={!!err(name)}
      helperText={err(name)?.message ?? helper}
    />
  )

  return (
    <Stack component="form" spacing={3} onSubmit={onSubmit} noValidate>
      <Stepper activeStep={step} alternativeLabel>
        {s.steps.map(label => (
          <Step key={label}>
            <StepLabel>{label}</StepLabel>
          </Step>
        ))}
      </Stepper>
      {formError && <Alert severity="error">{formError}</Alert>}

      {/* Campo trampa: fuera de pantalla (no solo display:none, que algunos bots ignoran) y fuera del tabulador. */}
      <Box
        aria-hidden
        sx={{ position: 'absolute', left: '-10000px', top: 'auto', width: '1px', height: '1px', overflow: 'hidden' }}
      >
        <label htmlFor="signup-website">{s.website}</label>
        <input id="signup-website" type="text" tabIndex={-1} autoComplete="off" {...register('website')} />
      </Box>

      <Stack spacing={2} sx={{ display: step === 0 ? 'flex' : 'none' }}>
        <Controller
          control={control}
          name="plan"
          render={({ field: plan }) => (
            <PlanSelector
              value={plan.value}
              onChange={plan.onChange}
              pricing={pricing.data}
              pricingError={pricing.error ? toApiError(pricing.error).message : undefined}
            />
          )}
        />
      </Stack>

      <Grid container spacing={2} sx={{ display: step === 1 ? 'flex' : 'none' }}>
        <Grid size={{ xs: 12, md: 8 }}>{field('tenant.name', s.tenantName, s.tenantNameHelp)}</Grid>
        <Grid size={{ xs: 12, md: 4 }}>{field('tenant.cif', s.cif)}</Grid>
        <Grid size={12}>{field('pharmacy.name', s.pharmacyName)}</Grid>
        <Grid size={{ xs: 12, md: 6 }}>{field('pharmacy.province', s.province)}</Grid>
        <Grid size={{ xs: 12, md: 6 }}>{field('pharmacy.phone', s.phone)}</Grid>
      </Grid>

      <Stack spacing={2} sx={{ display: step === 2 ? 'flex' : 'none' }}>
        <Grid container spacing={2}>
          <Grid size={{ xs: 12, md: 6 }}>{field('owner.name', s.ownerName, undefined, 'given-name')}</Grid>
          <Grid size={{ xs: 12, md: 6 }}>{field('owner.last_name', s.ownerLastName, undefined, 'family-name')}</Grid>
          <Grid size={12}>{field('owner.email', s.ownerEmail, s.ownerEmailHelp, 'email')}</Grid>
        </Grid>
        {(['accept_terms', 'accept_privacy'] as const).map(name => (
          <Controller
            key={name}
            control={control}
            name={name}
            render={({ field: box, fieldState }) => (
              <Stack>
                <FormControlLabel
                  control={<Checkbox checked={box.value} onChange={e => box.onChange(e.target.checked)} />}
                  label={name === 'accept_terms' ? s.acceptTerms : s.acceptPrivacy}
                />
                <MuiLink
                  component={Link}
                  href={name === 'accept_terms' ? '/legal/condiciones' : '/legal/privacidad'}
                  target="_blank"
                  variant="body2"
                >
                  {name === 'accept_terms' ? s.termsLink : s.privacyLink}
                </MuiLink>
                {fieldState.error && <FormHelperText error>{fieldState.error.message}</FormHelperText>}
              </Stack>
            )}
          />
        ))}
        {step === 2 && (
          <CaptchaField
            key={captchaKey}
            // Sin validar al llegar el token. Un token nuevo (widget nuevo tras un error) borra el aviso anterior.
            onToken={token => {
              setValue('captcha_token', token ?? '')
              if (token) clearErrors('captcha_token')
            }}
            error={err('captcha_token')?.message}
          />
        )}
      </Stack>

      <Stack direction="row" justifyContent="space-between">
        <Button onClick={() => setStep(step - 1)} disabled={step === 0}>
          {s.back}
        </Button>
        {step < 2 ? (
          // Claves distintas: si React reutilizara el mismo <button>, el clic en «Continuar» del paso 2
          // acabaría enviando el formulario al convertirse en type="submit".
          <Button key="next" variant="contained" onClick={() => void next()}>
            {s.next}
          </Button>
        ) : (
          <Button key="submit" type="submit" variant="contained" disabled={formState.isSubmitting}>
            {s.submit}
          </Button>
        )}
      </Stack>
    </Stack>
  )
}
