'use client'

import { Alert, Button, Stack, Step, StepLabel, Stepper, Typography } from '@mui/material'
import { useState } from 'react'
import { FormProvider, useForm } from 'react-hook-form'

import { CaptchaField } from '@/features/captcha/CaptchaField'
import { firstInvalidStep, showIssues, stepIssues, toCenterPayload, type StepContext } from '@/features/centers/schemas'
import { applyCenterErrors } from '@/features/centers/schemas/errors'
import { emptyCenterForm, type CenterForm, type CenterStep } from '@/features/centers/schemas/form'
import { CenterStepFields } from '@/features/centers/steps/CenterStepFields'
import { useStepFocus } from '@/features/centers/useStepFocus'
import { useUnsavedChangesGuard } from '@/features/centers/useUnsavedChangesGuard'
import { es } from '@/i18n/es'
import { toApiError, type ApiError } from '@/lib/api/errors'
import type { PublicCenterInvitation } from '@/lib/api/types'

import { useSubmitPublicCenter } from './publicApi'

const t = es.centerInvitations.public
const c = es.centers
const CTX: StepContext = { mode: 'public' }
const LAST: CenterStep = 7

type Props = {
  token: string
  invitation: PublicCenterInvitation
  onDone: (centerName: string) => void
  /** 404 o 410 al enviar: el enlace ya no sirve. */
  onGone: (error: ApiError) => void
}

/**
 * Los 7 pasos del asistente de 4B en modo público: sin estado ni farmacias (los fija la invitación) y con el
 * consentimiento RGPD en el paso 7. Misma navegación, validación y foco que `CenterWizard` (`useStepFocus`). Solo se
 * monta el paso actual; React Hook Form conserva los valores de los demás.
 */
export function PublicCenterWizard({ token, invitation, onDone, onGone }: Props) {
  const form = useForm<CenterForm>({ defaultValues: emptyCenterForm() })
  const { getValues, setError, clearErrors, formState } = form
  const submit = useSubmitPublicCenter(token)
  const [step, setStep] = useState<CenterStep>(1)
  const [formError, setFormError] = useState<string | null>(null)
  const { fieldsRef, headingRef, focusFirstError, focusStep } = useStepFocus()
  // Turnstile (hito 7) solo en el último paso: fuera del formulario de 4B, que comparte el asistente interno.
  const [captchaKey, setCaptchaKey] = useState(0)
  const [captchaToken, setCaptchaToken] = useState<string | null>(null)
  const [captchaError, setCaptchaError] = useState<string | null>(null)

  // Al terminar (o si el enlace deja de servir) el asistente se desmonta y el aviso desaparece con él.
  useUnsavedChangesGuard(formState.isDirty, c.unsavedConfirm)

  const goTo = (next: CenterStep) => {
    // Al salir del último paso el widget se desmonta y su token deja de servir.
    if (next !== LAST) setCaptchaToken(null)
    setCaptchaError(null)
    setStep(next)
    focusStep()
  }

  const validate = (target: CenterStep): boolean => {
    clearErrors()
    const issues = stepIssues(target, getValues(), CTX)
    showIssues(issues, setError)
    if (issues.length > 0) focusFirstError()

    return issues.length === 0
  }

  const next = () => {
    if (validate(step)) goTo((step + 1) as CenterStep)
  }

  const send = async () => {
    setFormError(null)
    setCaptchaError(null)
    const invalid = firstInvalidStep(getValues(), CTX)

    if (invalid !== null) {
      goTo(invalid)
      validate(invalid)

      return
    }

    if (!captchaToken) {
      setCaptchaError(es.captcha.required)

      return
    }

    try {
      const result = await submit.mutateAsync({
        ...toCenterPayload(getValues(), 'public'),
        captcha_token: captchaToken,
      })
      onDone(result.nombre_centro)
    } catch (error) {
      const apiError = toApiError(error)
      // El token ya se ha gastado (o caducado): cualquier reintento necesita otro (widget nuevo).
      setCaptchaToken(null)
      setCaptchaKey(key => key + 1)

      if (apiError.status === 404 || apiError.status === 410) {
        onGone(apiError)

        return
      }

      const captchaMessage = apiError.fieldErrors.captcha_token?.[0]
      if (captchaMessage) {
        setCaptchaError(captchaMessage)

        return
      }

      // Un único POST con los 7 pasos: se vuelve al primer paso con errores (el consentimiento es del 7).
      const first = applyCenterErrors(apiError, setError)
      if (first !== null) {
        goTo(first)
        focusFirstError()

        return
      }

      setFormError(apiError.status === 429 ? t.tooMany : apiError.message)
    }
  }

  return (
    <FormProvider {...form}>
      <Stack
        component="form"
        spacing={3}
        noValidate
        onSubmit={event => {
          event.preventDefault()
          if (step === LAST) void send()
          else next()
        }}
      >
        <Typography variant="caption" color="text.secondary" sx={{ display: { xs: 'block', md: 'none' } }}>
          {c.stepCaption(step, c.steps.length, c.steps[step - 1])}
        </Typography>
        <Stepper activeStep={step - 1} alternativeLabel sx={{ display: { xs: 'none', md: 'flex' } }}>
          {c.steps.map(label => (
            <Step key={label}>
              <StepLabel>{label}</StepLabel>
            </Step>
          ))}
        </Stepper>
        <Typography variant="h2" component="h2" tabIndex={-1} ref={headingRef} sx={{ outline: 'none' }}>
          {c.stepTitles[step - 1]}
        </Typography>
        {formError && <Alert severity="error">{formError}</Alert>}

        <div ref={fieldsRef}>
          <CenterStepFields step={step} mode="public" options={invitation.options} />
        </div>

        {step === LAST && (
          <>
            <Typography variant="body2" color="text.secondary">
              {t.consentText(invitation.tenant_name)}
            </Typography>
            <CaptchaField
              key={captchaKey}
              onToken={token => {
                setCaptchaToken(token)
                if (token) setCaptchaError(null)
              }}
              error={captchaError ?? undefined}
            />
          </>
        )}

        <Stack direction="row" justifyContent="flex-end" spacing={1}>
          {step > 1 && <Button onClick={() => goTo((step - 1) as CenterStep)}>{c.back}</Button>}
          <Button type="submit" variant="contained" disabled={submit.isPending}>
            {step === LAST ? t.submit : c.next}
          </Button>
        </Stack>
      </Stack>
    </FormProvider>
  )
}
